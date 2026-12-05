<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotMultipartUnderstandingAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Models\Category;
use App\Models\Product;
use App\Services\Chatbot\ChatbotAiAdapter;
use App\Services\Chatbot\ChatbotFailureTrace;
use App\Services\Chatbot\ChatbotProviderBudget;
use App\Services\Chatbot\ChatbotReplyPrompt;
use GuzzleHttp\Psr7\Response;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config([
        'ai_integration.enabled' => true,
        'ai_integration.gemini.max_calls' => 2,
        'ai_integration.gemini.validation_enabled' => true,
        'ai_integration.reply_prompt.enabled' => true,
        'ai_integration.reply_prompt.origin' => 'https://python.internal',
        'ai_integration.reply_prompt.token' => 'test-prompt-token',
        'ai_integration.reply_prompt.languages' => ['tl', 'en'],
    ]);
    Http::preventStrayRequests();
});

function replyPromptCatalogContext(): array
{
    return [
        'products' => [['id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00', 'inventory' => ['status' => 'in_stock']]],
        'interpreted_intent' => [
            'focus' => 'recommendation',
            'conversation' => ['turn' => 'refine', 'constraint_changes' => ['budget' => 'changed', 'private_field' => 'changed']],
        ],
    ];
}

test('sends only bounded metadata to Python and reviews the assisted Gemini draft', function (string $verdict) {
    Http::fake(['https://python.internal/internal/v1/reply-prompt' => Http::response([
        'version' => 1, 'template_revision' => 'catalog-reply-v1', 'instructions' => 'Acknowledge the revised budget.',
    ])]);
    $answer = 'Ang Atlas SSD ay PHP 2,000.';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => $verdict]])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Recommend Atlas SSD under PHP 3,000.', replyPromptCatalogContext(), 'tl', scopeChecked: true);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-prompt-token')
        && json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR) === ['version' => 1, 'language' => 'tl', 'reply_type' => 'recommendation',
            'action' => 'refine', 'constraint_changes' => ['budget' => 'changed']]);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->agent->instructions(), 'Acknowledge the revised budget.')
        && str_contains($prompt->agent->instructions(), 'Use only supplied evidence') && str_contains($prompt->prompt, 'Atlas SSD'));
    ChatbotValidationAgent::assertPromptedTimes(1);
    expect(app(ChatbotProviderBudget::class)->usage()['calls'])->toBe(2)
        ->and($result['successful'])->toBe($verdict === 'approve')
        ->and($result['text'])->toBe($verdict === 'approve' ? $answer : null);
})->with(['approve', 'reject']);

test('keeps the existing reviewed prompt when Python is unavailable or invalid', function (string $failure) {
    Http::fake(['https://python.internal/internal/v1/reply-prompt' => $failure === 'timeout'
        ? Http::failedConnection()
        : Http::response(['version' => 1, 'template_revision' => 'different', 'instructions' => 'Unexpected guidance.'])]);
    $answer = 'Atlas SSD costs PHP 2,000.';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Recommend Atlas SSD.', replyPromptCatalogContext(), scopeChecked: true);

    expect($result['text'])->toBe($answer)
        ->and(app(ChatbotFailureTrace::class)->stages[0])->toMatchArray(['stage' => 'reply_prompt', 'status' => 'invalid_response']);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => ! str_contains($prompt->agent->instructions(), 'WORDING GUIDANCE'));
    ChatbotValidationAgent::assertPromptedTimes(1);
    Http::assertSentCount(1);
})->with(['timeout', 'invalid revision']);

test('aborts Python replies above the byte limit while downloading and keeps the local prompt', function (array $headers) {
    Http::fake(function (Request $request, array $options) use ($headers) {
        $sink = $options['sink'];
        try {
            $options['on_headers'](new Response(200, $headers));
        } catch (LengthException $exception) {
            expect($sink->getSize())->toBe(0);

            throw $exception;
        }
        expect($sink->write(str_repeat(' ', 2048)))->toBe(2048);
        try {
            $sink->write('x');
        } finally {
            expect($sink->getSize())->toBe(2048);
        }

        return Http::response([], 200, $headers);
    });
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => 'Atlas SSD costs PHP 2,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $result = app(ChatbotAiAdapter::class)->grounded('Recommend Atlas SSD.', replyPromptCatalogContext(), scopeChecked: true);

    expect($result['text'])->toBe('Atlas SSD costs PHP 2,000.')
        ->and(app(ChatbotFailureTrace::class)->stages[0])->toMatchArray(['stage' => 'reply_prompt', 'status' => 'invalid_response']);
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => ! str_contains($prompt->agent->instructions(), 'WORDING GUIDANCE'));
    ChatbotValidationAgent::assertPromptedTimes(1);
})->with(['advertised length' => [['Content-Length' => '2049']], 'chunked' => [['Transfer-Encoding' => 'chunked']]]);

test('records eligibility for the evaluation baseline without a Python request', function () {
    config(['ai_integration.evaluation' => true, 'ai_integration.reply_prompt.live_evaluation' => false]);
    $instructions = app(ChatbotReplyPrompt::class)->instructions(
        replyPromptCatalogContext()['interpreted_intent'], 'en', app(ChatbotProviderBudget::class),
    );

    expect($instructions)->toBeNull()
        ->and(app(ChatbotFailureTrace::class)->replyPromptEligible)->toBeTrue()
        ->and(app(ChatbotFailureTrace::class)->stages)->toBe([]);
    Http::assertNothingSent();
});

test('skips Python for protected messages and disabled or unevaluated cohorts', function () {
    Http::fake();
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:42'], 'answer' => 'Atlas SSD costs PHP 2,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();
    $adapter = app(ChatbotAiAdapter::class);
    $context = replyPromptCatalogContext();

    expect($adapter->grounded('Recommend Atlas SSD and check my order BF-123456.', $context, scopeChecked: true)['successful'])->toBeFalse();
    $adapter->grounded('Recommend Atlas SSD.', $context, 'hil', scopeChecked: true);
    $adapter->beginTurn();
    config(['ai_integration.evaluation' => true]);
    $adapter->grounded('Recommend Atlas SSD.', $context, scopeChecked: true);
    $adapter->beginTurn();
    config(['ai_integration.evaluation' => false, 'ai_integration.reply_prompt.enabled' => false]);
    $adapter->grounded('Recommend Atlas SSD.', $context, scopeChecked: true);

    ChatbotEvidenceAgent::assertPromptedTimes(3);
    Http::assertNothingSent();
});

test('requires a staging comparison before an evaluator can call the Python helper', function () {
    $this->artisan('chatbot:evaluate', ['--live-reply-prompt' => true])
        ->expectsOutput('Live reply prompts require a staging comparison and explicitly enabled Python reply prompts.')
        ->assertFailed();
    Http::assertNothingSent();
});

test('uses the configured development CA only for the local loopback origin', function (string $environment, string $origin, bool $useDevelopmentCa) {
    app()->instance('env', $environment);
    config(['ai_integration.reply_prompt.origin' => $origin, 'ai_integration.reply_prompt.local_ca_bundle' => __FILE__]);
    Http::fake(function (Request $request, array $options) use ($origin, $useDevelopmentCa) {
        expect($request->url())->toBe($origin.'/internal/v1/reply-prompt')
            ->and($options['verify'] ?? true)->toBe($useDevelopmentCa ? __FILE__ : true);

        return Http::response(['version' => 1, 'template_revision' => 'catalog-reply-v1', 'instructions' => 'Answer in plain language.']);
    });

    $instructions = app(ChatbotReplyPrompt::class)->instructions(
        replyPromptCatalogContext()['interpreted_intent'], 'en', app(ChatbotProviderBudget::class),
    );

    expect($instructions)->toBe('Answer in plain language.');
})->with([
    'local loopback' => ['local', 'https://127.0.0.1:3443', true],
    'local remote' => ['local', 'https://python.internal', false],
    'staging loopback' => ['staging', 'https://127.0.0.1:3443', false],
]);

test('the customer route uses Python wording for a model-led catalog reply', function (bool $fullPipeline) {
    config(['ai_integration.model_led' => true, 'ai_integration.full_catalog_pipeline' => $fullPipeline,
        'ai_integration.multipart' => $fullPipeline, 'ai_integration.gemini.max_calls' => 3, 'scout.driver' => 'null']);
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => 'Storage']))
        ->create(['name' => 'Atlas SSD', 'price' => 2000, 'discount_price' => null]);
    Http::fake(['https://python.internal/internal/v1/reply-prompt' => Http::response([
        'version' => 1, 'template_revision' => 'catalog-reply-v1', 'instructions' => 'Lead with the listed price.',
    ])]);
    $understanding = $fullPipeline ? ChatbotMultipartUnderstandingAgent::class : ChatbotUnderstandingAgent::class;
    $understanding::fake([[
        'outcome' => 'supported', 'intent' => 'facts', 'language' => 'en', 'category_key' => 'storage',
        'search_query' => 'Atlas SSD', 'product_mentions' => ['Atlas SSD'], 'attributes' => ['price'],
        'maximum_php' => null, 'excluded_brands' => [], 'brand' => '', 'capacity' => '', 'use_case' => '',
        'reference' => 'new', 'position' => 0, 'clarification' => 'none',
    ]])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:'.$product->id], 'answer' => 'Atlas SSD costs PHP 2,000.']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();

    $this->postJson('/api/v1/chatbot', ['message' => 'What is the price of Atlas SSD?'])
        ->assertOk()->assertJsonPath('data.source', 'gemini')->assertJsonPath('data.presentation.products.0.id', $product->id);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['reply_type'] === 'catalog_fact'
        && $request['action'] === 'new_search' && str_contains($request->body(), '"constraint_changes":{}'));
    ChatbotEvidenceAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->agent->instructions(), 'Lead with the listed price.'));
    ChatbotValidationAgent::assertPromptedTimes(1);
})->with(['single scope' => false, 'full catalog pipeline' => true]);
