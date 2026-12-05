<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotIntentAgent;
use App\Ai\Agents\ChatbotMultipartAnswerAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Services\Chatbot\ChatbotAiAdapter;
use App\Services\Chatbot\ChatbotFailureTrace;
use App\Services\Chatbot\ChatbotGroundedResponse;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['ai_integration.enabled' => true]));

test('multiple catalog matches receive a reviewed conversational comparison', function () {
    config(['ai_integration.gemini.deadline_seconds' => 60]);
    config(['ai_integration.enabled' => true, 'ai_integration.gemini.max_calls' => 2, 'ai_integration.gemini.tokens_per_minute' => 20000, 'ai_integration.gemini.response_timeout_seconds' => 28, 'ai_integration.gemini.validation_timeout_seconds' => 18]);
    $category = Category::factory()->create(['name' => 'Storage']);
    $first = Product::factory()->for($category)->create(['name' => 'Atlas SSD', 'price' => 2000, 'discount_price' => null]);
    $second = Product::factory()->for($category)->create(['name' => 'Orion SSD', 'price' => 3000, 'discount_price' => null]);
    Inventory::factory()->for($first)->create(['quantity' => 10]);
    Inventory::factory()->for($second)->create(['quantity' => 10]);
    $answer = 'Atlas SSD is PHP 2,000 and Orion SSD is PHP 3,000. Atlas SSD has the lower listed price. What capacity do you need?';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:'.$first->id, 'product:'.$second->id], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $response = $this->postJson('/chatbot', ['message' => 'Compare Atlas SSD versus Orion SSD prices'])
        ->assertOk()->assertJsonPath('presentation.intro', 'Atlas SSD has the lower listed price. What capacity do you need?')
        ->assertJsonPath('source', 'gemini');
    expect($response->json('message'))->toContain('Price: PHP 2,000.00', 'Price: PHP 3,000.00');

    ChatbotEvidenceAgent::assertPromptedTimes(1);
    ChatbotValidationAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt) => $prompt->timeout === 28);
    ChatbotEvidenceAgent::assertPrompted(function ($prompt) use ($first, $second): bool {
        $fields = $prompt->agent->schema(new JsonSchemaTypeFactory);
        $evidenceIds = $fields['evidence_ids']->toArray();

        $ids = $evidenceIds['items']['enum'];

        return $evidenceIds['minItems'] === 1 && $evidenceIds['maxItems'] === 6
            && array_values(array_filter($ids, fn (string $id): bool => str_starts_with($id, 'product:'))) === ['product:'.$first->id, 'product:'.$second->id];
    });
    ChatbotValidationAgent::assertPrompted(fn ($prompt) => $prompt->timeout === 18);
    Http::assertNothingSent();
});

test('natural answers cannot bypass numeric anchors or the required reviewer', function (string $answer, string $verdict, int $calls, int $reviewCalls) {
    config(['ai_integration.gemini.max_calls' => $calls]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => $verdict]])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('price', ['products' => [[
        'id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00', 'inventory' => ['status' => 'in_stock'],
    ]]]);

    expect($result['successful'])->toBeFalse();
    expect($result['text'])->toBeNull();
    ChatbotValidationAgent::assertPromptedTimes($reviewCalls);
    Http::assertNothingSent();
})->with([
    'invented price' => ['Atlas SSD costs PHP 1,999.', 'approve', 2, 0],
    'unsupported performance' => ['Atlas SSD is the fastest drive.', 'reject', 2, 1],
    'review budget unavailable' => ['Atlas SSD costs PHP 2,000.', 'approve', 1, 0],
    'compatibility claim' => ['Atlas SSD is compatible with your motherboard.', 'approve', 2, 0],
    'untrusted markup' => ['<script>alert(1)</script>', 'approve', 2, 0],
]);

test('malformed citations report their specific failure before provider review', function (array $ids, string $reason) {
    config(['ai_integration.gemini.max_calls' => 2]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => $ids, 'answer' => 'Atlas SSD costs PHP 2,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake()->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('price', ['products' => [[
        'id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00', 'inventory' => ['status' => 'in_stock'],
    ]]]);

    expect($result['successful'])->toBeFalse();
    expect(app(ChatbotFailureTrace::class)->draftReason)->toBe($reason);
    ChatbotValidationAgent::assertPromptedTimes(0);
})->with([
    'empty' => [[], 'invalid_evidence_count'],
    'too many' => [array_fill(0, 7, 'product:42'), 'invalid_evidence_count'],
    'duplicate' => [['product:42', 'product:42'], 'duplicate_evidence'],
    'unknown' => [['product:999'], 'unknown_evidence'],
]);

test('budget discovery leaves numeric facts to the catalog presentation', function (string $opening, bool $successful) {
    config(['ai_integration.gemini.max_calls' => 2]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $opening]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Show me GPUs under PHP 10000.', [
        'products' => [['id' => 42, 'name' => 'Atlas RTX 4060', 'price' => '12000.00', 'discount_price' => '9000.00', 'inventory' => ['status' => 'in_stock']]],
        'interpreted_intent' => ['intent' => 'discovery'],
        'selection_constraints' => ['price' => ['maximum' => '10000.00', 'maximum_inclusive' => false]],
    ], scopeChecked: true);

    expect($result['successful'])->toBe($successful);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '"presentation":"catalog_cards"')
        && str_contains($prompt->agent->instructions(), 'avoid naming a best product'));
    ChatbotValidationAgent::assertPromptedTimes($successful ? 1 : 0);
    if ($successful) {
        ChatbotValidationAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '"presentation":"catalog_cards"')
            && str_contains($prompt->agent->instructions(), 'the application supplies the exact budget'));
    }
})->with([
    'short opening' => ['Here are the graphics cards that fit your budget.', true],
    'digits delegated to cards' => ['The Atlas RTX 4060 costs PHP 9,000.', false],
]);

test('comparison rejects a valid price attributed to the wrong digit-bearing model', function () {
    config(['ai_integration.gemini.max_calls' => 2]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42', 'product:43'], 'answer' => 'Atlas RTX 4060 costs PHP 3,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake()->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Compare Atlas RTX 4060 and Orion RX 7600 prices.', ['products' => [
        ['id' => 42, 'name' => 'Atlas RTX 4060', 'price' => '12000.00', 'discount_price' => '9000.00', 'inventory' => ['status' => 'in_stock']],
        ['id' => 43, 'name' => 'Orion RX 7600', 'price' => '3000.00', 'inventory' => ['status' => 'in_stock']],
    ]]);

    expect($result['successful'])->toBeFalse();
    ChatbotValidationAgent::assertPromptedTimes(0);
});

test('typed budget advice reviews a localized opening while delegating exact prices to product cards', function (string $opening, bool $passes) {
    config(['ai_integration.typed_claims' => true, 'ai_integration.gemini.max_calls' => 2]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $opening]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve', 'reason' => 'none']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('May marerekomenda ba kayong GPU na hanggang PHP 5000?', [
        'products' => [['id' => 42, 'name' => 'Atlas GPU', 'price' => '4000.00']],
        'interpreted_intent' => ['focus' => 'recommendation'],
        'selection_constraints' => ['price' => ['maximum' => '5000.00', 'maximum_inclusive' => true]],
    ], 'tl', scopeChecked: true);

    expect($result['successful'])->toBe($passes);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"presentation":"catalog_cards"')
        && ! str_contains($prompt->prompt, '"typed_facts"')
        && str_contains($prompt->agent->instructions(), 'only evidence_ids and a localized selection summary'));
    ChatbotValidationAgent::assertPromptedTimes($passes ? 1 : 0);
    if ($passes) {
        ChatbotValidationAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"typed_facts"')
            && str_contains($prompt->prompt, '"claims":[]'));
    } else {
        expect(app(ChatbotFailureTrace::class)->typedClaimFailure)->toBe('uncovered_currency');
    }
})->with([
    'localized opening' => ['Pasok sa budget mo ang mga ipinakitang pagpipilian.', true],
    'unverified amount in prose' => ['PHP 3,500.00 ang halaga.', false],
]);

test('typed claim diagnostics identify malformed drafts without changing the acceptance decision', function (string $variant, string $expected) {
    $renderer = app(ChatbotGroundedResponse::class);
    $facts = ['product:42' => ['price_php' => '4000.00']];
    $answer = 'PHP 4,000.00 ang Atlas GPU.';
    $claim = ['evidence_id' => 'product:42', 'field' => 'price_php', 'value' => '4000.00', 'excerpt' => $answer];
    $draft = ['answer' => $answer, 'evidence_ids' => ['product:42'], 'claims' => [$claim]];
    expect($renderer->validTypedClaims($draft, $facts))->toBeTrue();

    $draft = match ($variant) {
        'shape' => [...$draft, 'claims' => [$claim['value']]],
        'excerpt' => [...$draft, 'claims' => [[...$claim, 'excerpt' => 'Other text']]],
        'duplicate' => [...$draft, 'claims' => [$claim, $claim]],
        'currency' => [...$draft, 'answer' => 'PHP 4,500.00 ang Atlas GPU.',
            'claims' => [[...$claim, 'excerpt' => 'PHP 4,500.00 ang Atlas GPU.']]],
        'uncovered' => [...$draft, 'answer' => $answer.' PHP 5,000.00.'],
    };

    expect($renderer->typedClaimFailure($draft, $facts))->toBe($expected)
        ->and($renderer->validTypedClaims($draft, $facts))->toBeFalse();
})->with([
    ['shape', 'invalid_shape'],
    ['excerpt', 'invalid_excerpt'],
    ['duplicate', 'duplicate_claim'],
    ['currency', 'currency_mismatch'],
    ['uncovered', 'uncovered_currency'],
]);

test('typed claim mode minimizes the generated and reviewed prompt and verifies the cited product value', function (string $claimValue, array $review, bool $success, int $reviewCount) {
    config([
        'ai_integration.typed_claims' => true,
        'ai_integration.model_led' => true,
        'ai_integration.gemini.max_calls' => 2,
    ]);
    $answer = 'Atlas SSD costs PHP 2,000.';
    ChatbotEvidenceAgent::fake([[
        'answer' => $answer,
        'evidence_ids' => ['product:42'],
        'claims' => [['evidence_id' => 'product:42', 'field' => 'price_php', 'value' => $claimValue, 'excerpt' => $answer]],
    ]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([$review])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('What is the Atlas SSD price? Marina Example.', [
        'products' => [['id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00', 'description' => 'Untrusted description']],
        'interpreted_intent' => ['resolved_constraints' => ['search_query' => 'Marina Example', 'price' => []]],
    ], scopeChecked: true);

    expect($result['successful'])->toBe($success);
    expect(app(ChatbotFailureTrace::class)->typedClaimFailure)->toBe($claimValue === '2000.00' ? null : 'evidence_mismatch');
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"price_php":"2000.00"')
        && ! str_contains($prompt->prompt, 'Marina Example')
        && ! str_contains($prompt->prompt, 'Untrusted description'));
    ChatbotValidationAgent::assertPromptedTimes($reviewCount);
    if ($reviewCount > 0) {
        ChatbotValidationAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"claims"')
            && ! str_contains($prompt->prompt, 'Marina Example'));
    }
    Http::assertNothingSent();
})->with([
    'supported exact price' => ['2000.00', ['verdict' => 'approve', 'reason' => 'none'], true, 1],
    'price mapped to wrong subject or value' => ['3000.00', ['verdict' => 'approve', 'reason' => 'none'], false, 0],
    'incomplete review' => ['2000.00', ['verdict' => 'approve'], false, 1],
]);

test('typed multipart drafts retain section-scoped facts and cannot cite another section', function (bool $crossed) {
    config(['ai_integration.typed_claims' => true, 'ai_integration.gemini.max_calls' => 2]);
    $parts = [
        ['id' => 'first', 'heading' => 'Storage', 'intent' => [], 'context' => ['products' => [['id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00']]]],
        ['id' => 'second', 'heading' => 'Memory', 'intent' => [], 'context' => ['products' => [['id' => 43, 'name' => 'Orion RAM', 'price' => '3000.00']]]],
    ];
    $firstId = $crossed ? 'second:product:43' : 'first:product:42';
    $first = 'Atlas SSD costs PHP 2,000.';
    $second = 'Orion RAM costs PHP 3,000.';
    ChatbotMultipartAnswerAgent::fake([['answers' => [
        ['part_id' => 'first', 'answer' => $first, 'evidence_ids' => [$firstId],
            'claims' => [['evidence_id' => $firstId, 'field' => 'price_php', 'value' => '2000.00', 'excerpt' => $first]]],
        ['part_id' => 'second', 'answer' => $second, 'evidence_ids' => ['second:product:43'],
            'claims' => [['evidence_id' => 'second:product:43', 'field' => 'price_php', 'value' => '3000.00', 'excerpt' => $second]]],
    ]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve', 'reason' => 'none']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Compare RAM and SSD prices', ['parts' => $parts], scopeChecked: true);

    expect($result['successful'])->toBe(! $crossed);
    ChatbotValidationAgent::assertPromptedTimes($crossed ? 0 : 1);
    Http::assertNothingSent();
})->with([false, true]);

test('language focus and explicit catalog constraints reach the model without personal text', function () {
    config(['ai_integration.gemini.max_calls' => 2]);
    $answer = 'Ang Atlas SSD ay PHP 2,000. Anong kapasidad ang kailangan mo?';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Recommend SSD under PHP 5000, not Intel. Maria Santos.', ['products' => [[
        'id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00', 'inventory' => ['status' => 'in_stock'],
    ]]], 'tl');

    expect($result['successful'])->toBeTrue();
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, '"language":"tl"')
        && str_contains($prompt->prompt, '5000') && str_contains($prompt->prompt, 'intel')
        && ! str_contains($prompt->prompt, 'Maria') && ! str_contains($prompt->prompt, 'Santos'));
    Http::assertNothingSent();
});

test('recommendations use budget eligible alternatives and explain only supplied catalog attributes', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.advice_enabled' => true, 'ai_integration.gemini.max_calls' => 2, 'ai_integration.gemini.tokens_per_minute' => 20000]);
    $category = Category::factory()->create(['name' => 'Graphics Cards']);
    $product = Product::factory()->for($category)->create(['name' => 'Atlas GPU', 'brand' => 'AMD', 'price' => 12000, 'discount_price' => null, 'description' => 'Dual fan cooling.']);
    $excluded = Product::factory()->for($category)->create(['name' => 'Intel GPU', 'brand' => 'Intel', 'price' => 9000, 'discount_price' => null]);
    $expensive = Product::factory()->for($category)->create(['name' => 'Orion GPU', 'price' => 25000, 'discount_price' => null]);
    foreach ([$product, $excluded, $expensive] as $item) {
        Inventory::factory()->for($item)->create(['quantity' => 10]);
    }
    $answer = 'Atlas GPU is PHP 12,000 and its catalog description lists dual fan cooling. I cannot infer gaming performance from that alone. Which games and monitor resolution will you use?';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:'.$product->id], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $response = $this->postJson('/chatbot', ['message' => 'Recommend gaming GPU under PHP 15000, not Intel'])
        ->assertOk()->assertJsonPath('source', 'gemini');
    expect($response->json('message'))->toContain('dual fan cooling', 'I cannot infer gaming performance from that alone.', 'Which games and monitor resolution will you use?', 'Price: PHP 12,000.00');

    ChatbotEvidenceAgent::assertPrompted(fn ($prompt) => str_contains($prompt->prompt, 'Dual fan cooling')
        && ! str_contains($prompt->prompt, 'Intel GPU') && ! str_contains($prompt->prompt, 'Orion GPU'));
    Http::assertNothingSent();
});

test('unclear selection requests use scope generation and review within the three role budget', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.advice_enabled' => true, 'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 30000]);
    $product = Product::factory()->available()->create(['name' => 'Atlas GPU', 'price' => 12000, 'discount_price' => null]);
    ChatbotIntentAgent::fake([['outcome' => 'supported', 'category' => 'product', 'intent' => 'catalog_recommendation', 'language' => 'en']])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:'.$product->id], 'answer' => 'Atlas GPU is PHP 12,000. What will you use it for?']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $this->postJson('/chatbot', ['message' => 'Help me choose GPU under PHP 15000'])
        ->assertOk()->assertJsonPath('source', 'gemini')->assertJsonPath('presentation.intro', 'What will you use it for?')
        ->assertJsonPath('presentation.products.0.id', $product->id);

    ChatbotIntentAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertPromptedTimes(1);
    ChatbotValidationAgent::assertPromptedTimes(1);
    Http::assertNothingSent();
});

test('server checks reject swapped product prices before model review', function () {
    config(['ai_integration.gemini.max_calls' => 2, 'ai_integration.gemini.tokens_per_minute' => 20000]);
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:1', 'product:2'], 'answer' => 'Atlas SSD is PHP 3,000 and Orion SSD is PHP 2,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'reject']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('compare prices', ['products' => [
        ['id' => 1, 'name' => 'Atlas SSD', 'price' => '2000.00'],
        ['id' => 2, 'name' => 'Orion SSD', 'price' => '3000.00'],
    ]]);

    expect($result['successful'])->toBeFalse();
    expect($result['text'])->toBeNull();
    ChatbotValidationAgent::assertNeverPrompted();
    Http::assertNothingSent();
});
