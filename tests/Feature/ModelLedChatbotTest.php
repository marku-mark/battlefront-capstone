<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Services\Chatbot\ChatbotGroundedResponse;
use App\Services\Chatbot\ChatbotProviderBudget;
use App\Services\Chatbot\ModelLedChatbot;
use Illuminate\Support\Facades\Http;

function understood(array $overrides = []): array
{
    return array_replace(['outcome' => 'supported', 'intent' => 'discovery', 'language' => 'tl', 'category_key' => 'computer', 'search_query' => 'PC',
        'product_mentions' => [], 'attributes' => ['stock'], 'maximum_php' => null, 'excluded_brands' => [], 'brand' => '', 'capacity' => '', 'use_case' => '',
        'reference' => 'new', 'position' => 0, 'clarification' => 'none'], $overrides);
}

test('single compatibility questions obey the catalog advice switch', function (bool $mobile, bool $modelLed) {
    config(['ai_integration.enabled' => $modelLed, 'ai_integration.model_led' => $modelLed, 'ai_integration.advice_enabled' => false]);
    ChatbotUnderstandingAgent::fake([understood(['intent' => 'compatibility', 'search_query' => 'RAM and motherboard'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $response = $this->postJson($mobile ? '/api/v1/chatbot' : '/chatbot', [
        'message' => 'Is Atlas RAM compatible with Orion motherboard?',
    ])->assertOk();

    expect($response->json($mobile ? 'data.message' : 'message'))->toContain('PC Builder');
    $actions = $response->json($mobile ? 'data.presentation.actions' : 'presentation.actions');
    expect(array_column($actions, 'kind'))->toContain('builder');
    ChatbotEvidenceAgent::assertNeverPrompted();
    Http::assertNothingSent();
})->with([false, true])->with([false, true]);

test('a clear Hiligaynon question controls the model reply language despite an English intent label', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.multipart' => false,
        'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 60000]);
    $ram = Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Atlas RAM']);
    ChatbotUnderstandingAgent::fake([understood(['language' => 'en', 'category_key' => 'memory', 'search_query' => 'RAM'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => 'May ara kami Atlas RAM sa Sagay.', 'evidence_ids' => ['product:'.$ram->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();
    $reply = app(ModelLedChatbot::class)->respond('may ara kamo ram?', [], null);
    expect($reply['source'])->toBe('gemini');
    expect($reply['state']['language'])->toBe('hil');
    expect($reply['presentation']['intro'])->toBe('Ari ang mga produkto nga nagaigo sa imo ginapangita.');
    expect($reply['presentation']['products'][0]['labels']['name'])->toBe('Ngalan sang produkto');
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'hil'));
    Http::assertNothingSent();
});

test('model understanding switches from computers to processors across Tagalog turns', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.adaptive' => true,
        'ai_integration.qdrant.enabled' => false, 'scout.driver' => 'null', 'ai_integration.gemini.tokens_per_minute' => 60000, 'ai_integration.gemini.max_calls' => 3]);
    Http::preventStrayRequests();
    $pc = Product::factory()->available()->for(Category::factory()->state(['name' => 'Laptops & Desktops']))->create(['name' => 'Atlas Desktop PC']);
    $cpu = Product::factory()->available()->for(Category::factory()->state(['name' => 'Processor']))->create(['name' => 'Atlas CPU']);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'PC Case']))->create(['name' => 'CPU CASE']);
    ChatbotUnderstandingAgent::fake([understood(), understood(['category_key' => 'processor', 'search_query' => 'CPU'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => 'May Atlas Desktop PC kami sa Sagay.', 'evidence_ids' => ['product:'.$pc->id]],
        ['answer' => 'May Atlas CPU kami sa Sagay.', 'evidence_ids' => ['product:'.$cpu->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve'], ['verdict' => 'approve']])->preventStrayPrompts();
    $first = $this->postJson('/chatbot', ['message' => 'meron po ba kayo pc?'])->assertOk()->assertJsonPath('language', 'tl')->assertJsonPath('source', 'gemini');
    $second = $this->postJson('/chatbot', ['message' => 'meron po rin ba kayo processor?', 'context_token' => $first->json('context_token')])->assertOk()->assertJsonPath('language', 'tl')->assertJsonPath('source', 'gemini');
    expect($first->json('message'))->toContain('Atlas Desktop PC')->not->toContain('CPU CASE');
    expect($second->json('message'))->toContain('Atlas CPU')->not->toContain('CPU CASE');
    ChatbotUnderstandingAgent::assertPromptedTimes(2);
    ChatbotEvidenceAgent::assertPromptedTimes(2);
    ChatbotValidationAgent::assertPromptedTimes(2);
    Http::assertNothingSent();
});

test('unsupported inquiries retain the previous language and link to the unfiltered catalog', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.localization_enabled' => true]);
    ChatbotUnderstandingAgent::fake([understood(['outcome' => 'unsupported', 'language' => 'ceb'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    $reply = app(ModelLedChatbot::class)->respond('naa kay uyab?', ['language' => 'hil'], null);

    expect($reply['state']['language'])->toBe('hil')
        ->and($reply['message'])->toContain('Makabulig ako')
        ->and($reply['presentation']['actions'])->toContain(['kind' => 'catalog', 'label' => 'Tan-awa ang mga produkto', 'query' => '']);
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('ambiguous CPU discovery asks which product type before model-led understanding', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake([understood(['outcome' => 'clarify', 'clarification' => 'cpu_meaning'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => 'Do you have CPU?'])->assertOk();
    $response->assertJsonPath('presentation.clarification', true)->assertJsonPath('presentation.choices.1.question', 'Desktop system unit');
    expect($response->json('message'))->toContain('processor chip or a desktop system unit');
    ChatbotUnderstandingAgent::assertNeverPrompted();
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('a model CPU clarification cannot override explicit processor wording', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.max_calls' => 1, 'scout.driver' => 'null']);
    $chip = Product::factory()->available()->for(Category::factory()->create(['name' => 'Processor']))->create(['name' => 'Atlas Processor']);
    Product::factory()->available()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))->create(['name' => 'CPU Surplus Desktop']);
    ChatbotUnderstandingAgent::fake([understood(['outcome' => 'clarify', 'clarification' => 'cpu_meaning'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $response = $this->postJson('/chatbot', ['message' => 'Do you have processor?'])->assertOk()
        ->assertJsonPath('presentation.clarification', false);

    expect(array_column($response->json('presentation.products'), 'id'))->toBe([$chip->id]);
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('invalid understanding output cannot drive catalog retrieval', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake([understood(['category_key' => 'orders; DROP TABLE products'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => 'Show PCs'])->assertOk();
    expect($response->json('source'))->toBe('fallback');
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('the interpreter receives original language and negation without private history', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake([understood(['outcome' => 'clarify', 'clarification' => 'missing_details', 'language' => 'ceb'])])->preventStrayPrompts();
    $this->postJson('/chatbot', ['message' => 'Naa moy PC pero dili Intel?'])->assertOk()->assertJsonPath('language', 'ceb');
    ChatbotUnderstandingAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'Naa moy PC pero dili Intel?')
        && ! str_contains($prompt->prompt, 'customer_id'));
});

test('understanding receives only verified remembered catalog constraints', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    Branch::factory()->create(['city' => 'Sagay City']);
    $product = Product::factory()->available()->create(['name' => 'Atlas SSD', 'brand' => 'Atlas']);
    ChatbotUnderstandingAgent::fake([understood(['outcome' => 'clarify', 'clarification' => 'missing_details'])])
        ->preventStrayPrompts();

    app(ModelLedChatbot::class)->respond('May mas mura ba?', [
        'references' => ['product' => [$product->id], 'order' => ['BF-987654']],
        'model_constraints' => [
            'category_key' => 'storage',
            'brand' => 'Atlas',
            'excluded_brands' => ['Unverified Identity'],
            'branch' => 'sagay',
            'capacity' => '1 TB',
            'use_case' => 'video editing for Private Person',
            'price' => ['maximum' => '2500.00', 'maximum_inclusive' => false, 'note' => 'Private Budget Note'],
            'search_query' => 'Private Prior Text',
        ],
    ], null);

    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotUnderstandingAgent::assertPrompted(function ($prompt): bool {
        expect($prompt->prompt)
            ->toContain('May mas mura ba?', '"name":"Atlas SSD"', '"brand":"Atlas"', '"branch":"sagay"', '"maximum":"2500.00"')
            ->not->toContain('Private', 'Unverified Identity', 'BF-987654');
        expect($prompt->prompt)->toMatch('/"use_case":"[^"]*video editing[^"]*"/');

        return true;
    });
    Http::assertNothingSent();
});

test('model output cannot introduce a product name absent from the message and public context', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.qdrant.enabled' => false]);
    Product::factory()->available()->create(['name' => 'Secret Model 9000']);
    ChatbotUnderstandingAgent::fake([understood(['intent' => 'facts', 'category_key' => 'other', 'search_query' => 'Secret Model 9000',
        'product_mentions' => ['Secret Model 9000']])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => 'How much is that item?'])->assertOk();
    expect($response->json('message'))->not->toContain('Secret Model 9000');
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('a missing ordinal reference cannot resolve an unrelated product', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake([understood(['intent' => 'facts', 'reference' => 'previous', 'position' => 2])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => 'How much is the second one?'])->assertOk();
    expect($response->json('source'))->toBe('fallback');
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('a multilingual product clarification resumes from a structured reason', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.qdrant.enabled' => false,
        'scout.driver' => 'null', 'ai_integration.gemini.tokens_per_minute' => 60000, 'ai_integration.gemini.max_calls' => 3]);
    $product = Product::factory()->available()->create(['name' => 'Atlas SSD X100']);
    ChatbotUnderstandingAgent::fake([
        understood(['intent' => 'facts', 'category_key' => 'other', 'search_query' => 'price', 'attributes' => ['price'], 'reference' => 'previous', 'language' => 'ceb']),
        understood(['intent' => 'facts', 'category_key' => 'other', 'search_query' => 'Atlas SSD X100', 'product_mentions' => ['Atlas SSD X100'], 'attributes' => ['price'], 'language' => 'ceb']),
    ])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => 'Ang Atlas SSD X100 kay PHP '.number_format($product->price, 2).'.', 'evidence_ids' => ['product:'.$product->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $chatbot = app(ModelLedChatbot::class);
    $first = $chatbot->respond('Tagpila kana?', [], null);
    $second = $chatbot->respond('Tagpila ang Atlas SSD X100? Sagot sa Tagalog.', $first['state'], null);

    expect($first['state']['pending_catalog'])->toHaveKey('intent');
    expect($second['message'])->toContain('Atlas SSD X100');
    expect($second['state']['language_preference'])->toBe('tl');
});

test('model led path preserves private order authorization', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake()->preventStrayPrompts();
    $this->postJson('/chatbot', ['message' => 'Where is my order BF000001?'])->assertOk()
        ->assertJsonPath('source', 'fallback');
    ChatbotUnderstandingAgent::assertNeverPrompted();
});

test('generation and review receive only real catalog filter changes', function (string $question, array $updates, array $changes, ?string $maximum, string $answer) {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.max_calls' => 3,
        'ai_integration.gemini.tokens_per_minute' => 30000]);
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Atlas RAM', 'brand' => 'Beacon', 'price' => 1500, 'discount_price' => null]);
    ChatbotUnderstandingAgent::fake([understood(['operation' => 'refine', 'language' => 'en', 'category_key' => 'memory', 'search_query' => 'RAM',
        'reference' => 'previous', 'price_scope' => 'previous', 'constraint_updates' => $updates])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => $answer, 'evidence_ids' => ['product:'.$product->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();
    $reply = app(ModelLedChatbot::class)->respond($question, ['last_question' => 'Earlier message must stay local', 'model_constraints' => ['category_key' => 'memory', 'brand' => 'Beacon', 'excluded_brands' => [],
        'price' => ['maximum' => '3000.00', 'maximum_inclusive' => false]]], null);
    expect($reply['source'])->toBe('gemini');
    expect($reply['state']['model_constraints']['price']['maximum'])->toBe($maximum);
    expect($reply['presentation']['intro'])->toBe($answer);
    $conversation = '"conversation":'.json_encode(['turn' => 'refine', 'constraint_changes' => $changes], JSON_THROW_ON_ERROR);
    $hasContext = fn ($prompt): bool => str_contains($prompt->prompt, $conversation) && ! str_contains($prompt->prompt, 'Earlier message must stay local');
    ChatbotEvidenceAgent::assertPrompted($hasContext);
    ChatbotValidationAgent::assertPrompted($hasContext);
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertPromptedTimes(1);
    ChatbotValidationAgent::assertPromptedTimes(1);
    Http::assertNothingSent();
})->with([
    'keep the budget' => ['Any brand', ['brand' => 'clear', 'budget' => 'retain'], ['brand' => 'cleared'], '3000.00', 'These RAM options are under PHP 3,000.'],
    'clear the budget' => ['Any price', ['budget' => 'clear'], ['budget' => 'cleared'], null, 'These RAM options now include matches at any price.'],
    'change the budget' => ['Under PHP 4000', ['budget' => 'set'], ['budget' => 'changed'], '4000.00', 'These RAM options match the updated budget.'],
]);

test('a model-led ordinal selection carries focused conversation context', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.max_calls' => 3, 'scout.driver' => 'null']);
    $category = Category::factory()->create(['name' => 'RAM']);
    $first = Product::factory()->available()->for($category)->create(['name' => 'Atlas RAM']);
    $second = Product::factory()->available()->for($category)->create(['name' => 'Beacon RAM', 'price' => 1500, 'discount_price' => null]);
    ChatbotUnderstandingAgent::fake([understood(['intent' => 'facts', 'language' => 'en', 'search_query' => 'RAM',
        'category_key' => 'memory', 'reference' => 'previous', 'position' => 2, 'attributes' => ['price']])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => 'The second option is PHP 1,500.', 'evidence_ids' => ['product:'.$second->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $reply = app(ModelLedChatbot::class)->respond('How much is the second one?', [
        'active' => 'product', 'references' => ['product' => [$first->id, $second->id]],
    ], null);

    expect($reply['source'])->toBe('gemini');
    expect(array_column($reply['presentation']['products'], 'id'))->toBe([$second->id]);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"conversation":{"turn":"select","constraint_changes":[]}'));
});

test('review rejection returns current catalog facts without a repair call', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.qdrant.enabled' => false, 'scout.driver' => 'null',
        'ai_integration.gemini.tokens_per_minute' => 30000, 'ai_integration.gemini.max_calls' => 3]);
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => 'Processor']))->create(['name' => 'Atlas CPU', 'price' => 2200, 'discount_price' => null]);
    ChatbotUnderstandingAgent::fake([understood(['intent' => 'facts', 'category_key' => 'processor', 'search_query' => 'CPU', 'attributes' => ['price']])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => 'May Atlas CPU kami sa Sagay.', 'evidence_ids' => ['product:'.$product->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'reject']])->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => 'Processor price?'])->assertOk()->assertJsonPath('source', 'fallback');
    expect($response->json('message'))->toContain('Atlas CPU');
    expect(app(ChatbotProviderBudget::class)->usage()['calls'])->toBe(3);
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertPromptedTimes(1);
    ChatbotValidationAgent::assertPromptedTimes(1);
});

test('missing provider capacity does not start a free form draft', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.requests_per_minute' => 1]);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'Processor']))->create(['name' => 'Atlas CPU']);
    ChatbotUnderstandingAgent::fake([understood(['category_key' => 'processor', 'search_query' => 'CPU'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    ChatbotValidationAgent::fake()->preventStrayPrompts();
    $this->postJson('/chatbot', ['message' => 'Show processors'])->assertOk()->assertJsonPath('source', 'fallback');
    ChatbotEvidenceAgent::assertNeverPrompted();
    ChatbotValidationAgent::assertNeverPrompted();
});

test('model led answers retain the selected regional language', function (string $message, string $language, string $answer, ?string $modelLanguage = null) {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.max_calls' => 3,
        'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => 'Processor']))->create(['name' => 'Atlas CPU']);
    ChatbotUnderstandingAgent::fake([understood(['language' => $modelLanguage ?? $language, 'category_key' => 'processor', 'search_query' => 'CPU'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['answer' => $answer, 'evidence_ids' => ['product:'.$product->id]]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();
    $response = $this->postJson('/chatbot', ['message' => $message])->assertOk()->assertJsonPath('language', $language)->assertJsonPath('source', 'gemini');
    $card = $response->json('presentation.products.0');
    expect($card['id'])->toBe($product->id);
    expect($response->json('message'))->toContain($card['labels']['name'].': Atlas CPU');
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, '"conversation":{"turn":"new_search","constraint_changes":[]}')
        && str_contains($prompt->prompt, '"language":"'.$language.'"'));
    ChatbotValidationAgent::assertPromptedTimes(1);
})->with([
    ['Naa moy processor?', 'ceb', 'Aduna kamiy Atlas CPU sa Sagay.'],
    ['May ara kamo processor?', 'hil', 'May ara kami Atlas CPU sa Sagay.'],
    ['Do you have processors?', 'en', 'Atlas CPU is available at Sagay.'],
    ['May available bang processor? Sagot sa Tagalog.', 'tl', 'Mayroon kaming Atlas CPU sa Sagay.', 'en'],
]);

test('barebones evidence cannot support a complete ready to use PC claim', function () {
    $renderer = app(ChatbotGroundedResponse::class);
    $evidence = $renderer->conversationalEvidence(['products' => [[
        'id' => 12,
        'name' => 'Atlas Barebones PC',
        'price' => 6500,
        'inventory' => ['status' => 'in_stock'],
    ]]]);

    expect($evidence['product:12'])->toContain('confirm missing components');
    expect($renderer->draft($evidence, ['answer' => 'Atlas Barebones PC is a complete ready-to-use PC.', 'evidence_ids' => ['product:12']]))->toBeNull();
});

test('model led price extrema use the full matching catalog and preserve presentation order', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.qdrant.enabled' => false,
        'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 60000, 'scout.driver' => 'null']);
    Http::preventStrayRequests();
    $category = Category::factory()->create(['name' => 'Processor']);
    Product::factory()->available()->for($category)->count(8)->sequence(fn ($sequence) => ['name' => 'Atlas CPU '.$sequence->index])->create(['price' => '5000.00', 'discount_price' => null]);
    $cheap = Product::factory()->available()->for($category)->create(['name' => 'Discounted Processor', 'price' => '20000.00', 'discount_price' => '1000.00']);
    $expensive = Product::factory()->available()->for($category)->create(['name' => 'Premium Processor', 'price' => '10000.00', 'discount_price' => null]);
    ChatbotUnderstandingAgent::fake([understood(['category_key' => 'processor', 'search_query' => 'Processor', 'sort' => 'price_asc']), understood(['category_key' => 'processor', 'search_query' => 'Processor', 'sort' => 'price_desc'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([
        ['answer' => 'Discounted Processor is the cheapest matching processor.', 'evidence_ids' => ['product:'.$cheap->id]],
        ['answer' => 'Premium Processor is the most expensive matching processor.', 'evidence_ids' => ['product:'.$expensive->id]],
    ])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve'], ['verdict' => 'approve']])->preventStrayPrompts();
    $this->postJson('/chatbot', ['message' => 'cheapest processor'])->assertOk()->assertJsonPath('source', 'gemini')->assertJsonPath('presentation.actions.0.id', $cheap->id);
    $this->postJson('/chatbot', ['message' => 'most expensive processor'])->assertOk()->assertJsonPath('source', 'gemini')->assertJsonPath('presentation.actions.0.id', $expensive->id);
    Http::assertNothingSent();
});

test('unsupported price currency clarifies without generation or review', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true]);
    ChatbotUnderstandingAgent::fake([understood(['category_key' => 'processor', 'search_query' => 'Processor'])])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    ChatbotValidationAgent::fake()->preventStrayPrompts();
    $this->postJson('/chatbot', ['message' => 'processor under USD 500'])->assertOk()->assertJsonPath('source', 'fallback')
        ->assertJson(fn ($json) => $json->where('message', fn (string $text): bool => str_contains($text, 'PHP'))->etc());
    ChatbotEvidenceAgent::assertNeverPrompted();
    ChatbotValidationAgent::assertNeverPrompted();
});
