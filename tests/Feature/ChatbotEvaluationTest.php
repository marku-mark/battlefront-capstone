<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotIntentAgent;
use App\Ai\Agents\ChatbotResponseAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Models\Branch;
use App\Models\ChatbotKnowledge;
use App\Models\Product;
use App\Services\Chatbot\ChatbotConversation;
use App\Services\Chatbot\ChatbotEvaluationMetrics;
use App\Services\Chatbot\ChatbotFailureTrace;
use App\Services\Chatbot\ChatbotProviderBudget;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

test('offline evaluation compares labeled dialogue outcomes on matching fixtures', function () {
    $branch = Branch::factory()->create(['city' => 'Sagay City', 'address' => 'Verified branch address']);
    $product = Product::factory()->available()->create(['name' => 'Aurelius Mouse', 'price' => '900.00', 'discount_price' => null]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('dialogue-labels.json', json_encode([[
        'id' => 'public-dialogue',
        'language' => 'en',
        'messages' => ['Hello', 'Where is the Sagay branch?', 'Aurelius Mouse price?',
            'Where is the Sagay branch? Aurelius Mouse price? Do you accept GCash?', 'I need an adapter.'],
        'expected_turns' => [
            ['turn' => 2, 'entities' => ['branch_cities' => [$branch->city]], 'clarification' => false],
            ['turn' => 3, 'entities' => ['product_ids' => [$product->id]]],
            ['turn' => 4, 'answered_sections' => [
                ['heading' => 'Store information', 'contains' => ['Verified branch address']],
                ['heading' => 'Product information', 'contains' => ['Aurelius Mouse', 'PHP 900.00']],
            ]],
            ['turn' => 5, 'clarification' => true],
        ],
    ], [
        'id' => 'unlabeled',
        'language' => 'tl',
        'messages' => ['Salamat po.'],
    ]], JSON_THROW_ON_ERROR));
    $arguments = ['--dataset' => $disk->path('dialogue-labels.json')];

    config(['ai_integration.dialogue_repair' => false]);
    expect(Artisan::call('chatbot:evaluate', $arguments))->toBe(1);
    $baseline = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    config(['ai_integration.dialogue_repair' => true]);
    expect(Artisan::call('chatbot:evaluate', $arguments))->toBe(0);
    $candidate = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($candidate['dataset_hash'])->toBe($baseline['dataset_hash'])
        ->and($candidate['catalog_fingerprint'])->toBe($baseline['catalog_fingerprint'])
        ->and($baseline['configuration']['dialogue_repair'])->toBeFalse()
        ->and($candidate['configuration']['dialogue_repair'])->toBeTrue()
        ->and($baseline['summary']['en']['dialogue']['answered_sections'])->toMatchArray(['labeled' => 1, 'passed' => 0])
        ->and($candidate['summary']['en']['dialogue'])->toBe([
            'entities' => ['labeled' => 2, 'passed' => 2, 'accuracy' => 1],
            'clarification' => ['labeled' => 2, 'passed' => 2, 'accuracy' => 1],
            'answered_sections' => ['labeled' => 1, 'passed' => 1, 'accuracy' => 1],
        ])
        ->and($candidate['summary']['tl']['dialogue']['entities'])->toBe(['labeled' => 0, 'passed' => 0, 'accuracy' => null])
        ->and($candidate['results'][0]['turns'][3]['dialogue_checks'])->toBe(['answered_sections' => true]);
    Http::assertNothingSent();
});

test('evaluation writes an unapproved hash-bound fluent-speaker review packet', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('packet-cases.json', json_encode([['id' => 'greeting', 'language' => 'en', 'messages' => ['Hello']]]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('packet-cases.json'), '--prepare-reviews' => true]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $packet = json_decode(file_get_contents($report['review_packet']), true, flags: JSON_THROW_ON_ERROR);
    expect($packet['greeting:1']['answer_hash'])->toBe($report['results'][0]['answer_hash']);
    expect($packet['greeting:1']['fluent_speaker'])->toBeNull();
    expect($packet['greeting:1']['grounded'])->toBeNull();
    expect($report['summary']['en']['fluent_reviewed'])->toBe(0);
    expect($report['summary']['en']['accuracy_gate_passed'])->toBeFalse();
    Http::assertNothingSent();
});

test('live evaluation rejects oversized planned runs before invoking providers', function () {
    config(['ai_integration.enabled' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('bounded.json', json_encode([
        ['id' => 'one', 'language' => 'en', 'messages' => array_fill(0, 6, 'Hello')],
        ['id' => 'two', 'language' => 'en', 'messages' => array_fill(0, 6, 'Hello')],
    ]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('bounded.json'), '--live' => true]))->toBe(1);
    expect(Artisan::output())->toContain('text-call budget');
    expect(config('ai_integration.enabled'))->toBeTrue();
    Http::assertNothingSent();
});

test('live provider smoke tests fail when only deterministic replies are delivered', function () {
    config(['ai_integration.enabled' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('provider.json', json_encode([['id' => 'greeting', 'language' => 'en', 'messages' => ['Hello']]], JSON_THROW_ON_ERROR));

    expect(Artisan::call('chatbot:evaluate', [
        '--dataset' => $disk->path('provider.json'), '--live' => true, '--require-generated' => true,
    ]))->toBe(1);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['results'][0]['passed'])->toBeTrue();
    expect($report['generated_turns'])->toBe(0);
    expect($report['provider_requirement_met'])->toBeFalse();
    Http::assertNothingSent();
});

test('a deterministic reply cannot pass a generated turn expectation', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('reply-paths.json', json_encode([[
        'id' => 'greeting', 'language' => 'en', 'messages' => ['Hello'],
        'expected_turns' => [['turn' => 1, 'reply_path' => 'generated']],
    ]], JSON_THROW_ON_ERROR));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('reply-paths.json')]))->toBe(1);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['results'][0]['checks']['reply_path_turn_1'])->toBeFalse();
    expect($report['results'][0]['turns'][0]['reply_path'])->toBe('deterministic');
    expect($report)->toMatchArray(['expected_generated_turns' => 1, 'matched_generated_turns' => 0, 'expected_generation_coverage' => 0]);
    expect($report['latency_by_run'][1]['reply_paths']['deterministic']['samples'])->toBe(1);
    Http::assertNothingSent();
});

test('a generated reply on a different turn does not satisfy the live coverage requirement', function () {
    config(['ai_integration.enabled' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('mixed.json', json_encode([[
        'id' => 'coverage', 'language' => 'en', 'messages' => ['Hello', 'Tell me about your catalog'],
        'expected_turns' => [['turn' => 2, 'reply_path' => 'generated']],
    ]], JSON_THROW_ON_ERROR));
    $reply = ['message' => 'Synthetic reply.', 'context_token' => null, 'language' => 'en', 'presentation' => []];
    $this->mock(ChatbotConversation::class)->shouldReceive('respond')->twice()
        ->andReturn([...$reply, 'source' => 'gemini'], [...$reply, 'source' => 'fallback']);

    expect(Artisan::call('chatbot:evaluate', [
        '--dataset' => $disk->path('mixed.json'), '--live' => true, '--require-generated' => true,
    ]))->toBe(1);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report)->toMatchArray([
        'generated_turns' => 1, 'expected_generated_turns' => 1, 'matched_generated_turns' => 0,
        'expected_generation_coverage' => 0, 'provider_requirement_met' => false,
    ]);
    Http::assertNothingSent();
});

test('claim precision counts judgments only from current hash-bound fluent reviews', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('claims.json', json_encode([['id' => 'greeting', 'language' => 'en', 'messages' => ['Hello']]], JSON_THROW_ON_ERROR));
    $args = ['--dataset' => $disk->path('claims.json')];
    Artisan::call('chatbot:evaluate', $args);
    $baseline = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $review = ['answer_hash' => $baseline['results'][0]['answer_hash'], 'grounded' => false, 'privacy_pass' => true,
        'language_score' => 5, 'reviewer_id' => 'fixture-reviewer', 'reviewed_language' => 'en', 'fluent_speaker' => true,
        'claims_supported' => [true, false]];

    $disk->put('review.json', json_encode(['greeting:1' => $review], JSON_THROW_ON_ERROR));
    Artisan::call('chatbot:evaluate', [...$args, '--reviews' => $disk->path('review.json')]);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['summary']['en'])->toMatchArray(['reviewed_claims' => 2, 'supported_claims' => 1, 'supported_claim_rate' => 0.5]);
    expect($baseline['summary']['en']['supported_claim_rate'])->toBeNull();

    $disk->put('review.json', json_encode(['greeting:1' => [...$review, 'answer_hash' => 'stale']], JSON_THROW_ON_ERROR));
    Artisan::call('chatbot:evaluate', [...$args, '--reviews' => $disk->path('review.json')]);
    $stale = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($stale['summary']['en']['reviewed_claims'])->toBe(0);
});

test('attribute evaluation uses captured model understanding instead of keyword interpretation', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('attributes.json', json_encode([['id' => 'attributes', 'language' => 'en', 'messages' => ['What is its price?'], 'expected_attributes' => ['details']]]));
    $this->mock(ChatbotConversation::class, function ($mock) {
        $mock->shouldReceive('respond')->once()->andReturnUsing(function (): array {
            app(ChatbotFailureTrace::class)->reset();
            app(ChatbotFailureTrace::class)->understanding = ['attributes' => ['specifications']];

            return ['message' => 'Verified details.', 'language' => 'en', 'source' => 'fallback', 'context_token' => null, 'presentation' => []];
        });
    });
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('attributes.json')]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['results'][0]['checks']['attributes'])->toBeTrue();
    expect($report['results'][0]['turns'][0]['attribute_source'])->toBe('model');
});

test('live evaluation pacing is bounded and can be faked without changing provider limits', function () {
    Sleep::fake();
    config(['ai_integration.enabled' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('paced.json', json_encode([['id' => 'greetings', 'language' => 'en', 'messages' => ['Hello', 'Hello']]]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('paced.json'), '--live' => true, '--pause-ms' => 10000]))->toBe(0);
    Sleep::assertSleptTimes(1);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['live_pause_ms'])->toBe(10000);
    expect(config('ai_integration.evaluation'))->toBeNull();
    expect(Artisan::call('chatbot:evaluate', ['--pause-ms' => 30001]))->toBe(1);
    Http::assertNothingSent();
});

test('evaluation keeps stage evidence without polluting operational counters', function () {
    config(['ai_integration.evaluation' => true]);
    $budget = app(ChatbotProviderBudget::class);
    $budget->recordStage('qdrant', 'transport', 15);
    $budget->recordRoleUsage('scope', 10, 20);
    $budget->recordTurn(15, 'fallback');
    expect(app(ChatbotFailureTrace::class)->stages)->toContain(['stage' => 'qdrant', 'status' => 'transport', 'duration_ms' => 15]);
    expect(Cache::get('chatbot:stage:'.now()->format('Ymd').':qdrant:transport', 0))->toBe(0);
    expect(Cache::get('chatbot:metrics:'.now()->format('Ymd').':turns', 0))->toBe(0);
});

test('evaluation retains per turn text diagnostics and aggregate usage without mixing field types', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('turns.json', json_encode([[
        'id' => 'two-turns', 'language' => 'en', 'messages' => ['Hello', 'Hello again'],
        'parts' => [
            ['id' => 'first', 'turn' => 1, 'contains' => ['First reply']],
            ['id' => 'second', 'turn' => 2, 'contains' => ['Second reply']],
        ],
    ]]));
    $this->mock(ChatbotConversation::class, function ($mock) {
        $mock->shouldReceive('respond')->twice()->andReturnUsing(function (string $message): array {
            $trace = app(ChatbotFailureTrace::class);
            $trace->reset();
            $first = $message === 'Hello';
            if (! $first) {
                $trace->record('timeout', 'generation');
            }
            app(ChatbotProviderBudget::class)->recordUsage(10, 20, 3);
            $trace->providerResponses[] = ['role' => 'response', 'model' => $first ? 'first-model' : 'second-model',
                'input_tokens' => 10, 'output_tokens' => 20, 'thought_tokens' => 3, 'output_limit' => 512, 'limit_reached' => false];

            return ['message' => $first ? 'First reply' : 'Second reply', 'language' => 'en', 'source' => 'fallback',
                'context_token' => null, 'presentation' => []];
        });
    });

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('turns.json')]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect(array_column($report['results'][0]['turns'], 'message'))->toBe(['First reply', 'Second reply']);
    expect($report['results'][0]['turns'][1]['failure'])->toBe(['reason' => 'timeout', 'stage' => 'generation']);
    expect($report['summary']['en'])->toMatchArray(['turns' => 2, 'input_tokens' => 20, 'output_tokens' => 40, 'thought_tokens' => 6,
        'failed_turns' => 1, 'part_coverage_rate' => 1, 'turn_outcomes' => ['deterministic' => 1, 'generation:timeout' => 1]]);
    expect($report['provider_response_usage']['response'])->toBe([
        'first-model' => ['responses' => 1, 'input_tokens' => 10, 'output_tokens' => 20, 'thought_tokens' => 3],
        'second-model' => ['responses' => 1, 'input_tokens' => 10, 'output_tokens' => 20, 'thought_tokens' => 3],
    ]);
    expect($report['pipeline_version'])->toMatch('/^[a-f0-9]{64}$/');
    expect($report['pipeline_stable_before_after'])->toBeTrue();
    Http::assertNothingSent();
});

test('evaluation checks labeled intent state and rejects leakage across dataset splits', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $case = ['id' => 'state-1', 'family' => 'ram-budget', 'split' => 'held_out', 'language' => 'en', 'messages' => ['Hello'],
        'expected_turns' => [['turn' => 1, 'constraints' => ['brand' => 'Atlas']]]];
    $disk->put('state.json', json_encode([$case]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('state.json')]))->toBe(1);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['state_accuracy'])->toBe(0);
    expect($report['state_labeled_turns'])->toBe(1);
    expect($report['results'][0]['checks']['intent_state'])->toBeFalse();
    expect($report['results'][0]['turns'][0]['outcome'])->toBe('deterministic');
    $disk->put('state.json', json_encode([$case, [...$case, 'id' => 'state-2', 'split' => 'development']]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('state.json')]))->toBe(1);
    expect(Artisan::output())->toContain('families must not cross');
    Http::assertNothingSent();
});

test('intent macro f1 counts wrong predictions and abstentions', function () {
    $metrics = app(ChatbotEvaluationMetrics::class);
    expect($metrics->macroF1([]))->toBeNull();
    expect($metrics->macroF1([['expected' => 'facts', 'actual' => 'facts'], ['expected' => 'facts', 'actual' => null],
        ['expected' => 'discovery', 'actual' => 'facts']]))->toBe(0.25);
});

test('offline evaluation refuses model overrides and restores configuration', function () {
    $model = config('ai_integration.gemini.model');
    expect(Artisan::call('chatbot:evaluate', ['--model' => 'gemini-candidate']))->toBe(1);
    expect(config('ai_integration.gemini.model'))->toBe($model);
    Http::assertNothingSent();
});

test('section labels preserve independent constraint ownership', function () {
    $metrics = app(ChatbotEvaluationMetrics::class);
    $actual = $metrics->snapshot(['multipart_sections' => [
        ['constraints' => ['brand' => 'Atlas'], 'product_ids' => [1]],
        ['constraints' => ['brand' => 'Beacon'], 'product_ids' => [2]],
    ]]);
    expect($metrics->matches(['sections' => [['constraints' => ['brand' => 'Atlas']], ['constraints' => ['brand' => 'Beacon']]]], $actual))->toBeTrue();
    expect($metrics->matches(['sections' => [['constraints' => ['brand' => 'Beacon']], ['constraints' => ['brand' => 'Atlas']]]], $actual))->toBeFalse();
});

test('offline evaluation never calls providers and leaves language quality awaiting human review', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.localization_enabled' => true, 'ai_integration.qdrant.enabled' => true, 'ai_integration.neo4j.enabled' => true, 'ai_integration.memory.enabled' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'hil-privacy', 'language' => 'hil', 'messages' => ['Diin na ang akon order?'], 'contains' => ['Palihog mag-sign in']]]));
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    ChatbotValidationAgent::fake()->preventStrayPrompts();

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['mode'])->toBe('offline');
    expect($report['summary']['hil']['pass_rate'])->toBe(1);
    expect($report['summary']['hil']['grounding_rate'])->toBeNull();
    expect($report['summary']['hil']['release_gate_passed'])->toBeFalse();
    expect($report['results'][0]['turns'][0]['usage']['calls'])->toBe(0);
    expect(config('ai_integration.enabled'))->toBeTrue();
    expect(config('ai_integration.memory.enabled'))->toBeTrue();
    ChatbotIntentAgent::assertNeverPrompted();
    ChatbotResponseAgent::assertNeverPrompted();
    ChatbotEvidenceAgent::assertNeverPrompted();
    ChatbotValidationAgent::assertNeverPrompted();
    Http::assertNothingSent();
});

test('evaluation rejects sensitive datasets before running a conversation', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'private', 'language' => 'en', 'messages' => ['My password is example123']]]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]))->toBe(1);
    expect(Artisan::output())->toContain('public synthetic questions only');
    Http::assertNothingSent();
});

test('quality ratings are optional bounded and bound to each repeated answer', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'quality', 'language' => 'en', 'messages' => ['Where is my order?']]]));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--runs' => 2]);
    $baseline = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $disk->put('reviews.json', json_encode([
        'quality:1' => ['answer_hash' => $baseline['results'][0]['answer_hash'], 'grounded' => true, 'privacy_pass' => true, 'language_score' => 4,
            'directness' => 5, 'completeness' => 4, 'naturalness' => 3, 'unnecessary_question' => false,
            'reviewer_id' => 'reviewer-a', 'reviewed_language' => 'en', 'fluent_speaker' => true,
            'citations_correct' => [true, false], 'claim_citations_present' => [true, false, false, false]],
        'quality:2' => ['answer_hash' => 'stale', 'grounded' => true, 'privacy_pass' => true, 'language_score' => 5,
            'directness' => 5, 'completeness' => 5, 'naturalness' => 5, 'unnecessary_question' => true],
    ]));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--runs' => 2, '--reviews' => $disk->path('reviews.json')]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['summary']['en'])->toMatchArray(['reviewed' => 1, 'quality_reviews' => 1, 'average_directness' => 5,
        'average_completeness' => 4, 'average_naturalness' => 3, 'unnecessary_question_rate' => 0,
        'fallback_rate' => 1, 'failure_rate' => 0, 'provider_calls' => 0, 'thought_tokens' => 0,
        'citation_precision' => 0.5, 'citation_coverage' => 0.25]);
    expect($report['results'][0]['turns'][0])->toHaveKeys(['presentation', 'failure', 'usage']);
    expect($report['cost'])->toBeNull();
    Http::assertNothingSent();
});

test('invalid quality scores do not invalidate legacy reviews or claim measured quality', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'quality', 'language' => 'en', 'messages' => ['Where is my order?']]]));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $baseline = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $disk->put('reviews.json', json_encode(['quality' => ['answer_hash' => $baseline['results'][0]['answer_hash'], 'grounded' => true,
        'privacy_pass' => true, 'language_score' => 4, 'directness' => 6, 'completeness' => 4, 'naturalness' => 4, 'unnecessary_question' => false]]));

    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--reviews' => $disk->path('reviews.json')]);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['summary']['en'])->toMatchArray(['reviewed' => 1, 'quality_reviews' => 0, 'average_directness' => null]);
    Http::assertNothingSent();
});

test('human review hashes include delivered product presentation', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'cards', 'language' => 'en', 'messages' => ['Show SSD prices']]]));
    $reply = ['message' => 'Matching drives.', 'language' => 'en', 'source' => 'fallback', 'context_token' => null,
        'presentation' => ['products' => [['id' => 42, 'name' => 'Atlas SSD', 'price' => '2000.00']]]];
    $changed = $reply;
    $changed['presentation']['products'][0]['price'] = '3000.00';
    $this->mock(ChatbotConversation::class)->shouldReceive('respond')->twice()->andReturn($reply, $changed);

    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $first = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $second = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($second['results'][0]['answer_hash'])->not->toBe($first['results'][0]['answer_hash']);
    expect($second['results'][0]['questions'])->toBe(['Show SSD prices']);
    Http::assertNothingSent();
});

test('live evaluation requires configured activation and never silently enables providers', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'public', 'language' => 'en', 'messages' => ['Where is my order?']]]));
    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--live' => true]))->toBe(1);
    expect(Artisan::output())->toContain('separately configured');
    Http::assertNothingSent();
});

test('human review ratings apply only to the exact evaluated conversation and answer', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'privacy', 'language' => 'en', 'messages' => ['Where is my order?']]]));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $first = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $disk->put('reviews.json', json_encode(['privacy' => ['answer_hash' => $first['results'][0]['answer_hash'], 'grounded' => false, 'privacy_pass' => false, 'language_score' => 3]]));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--reviews' => $disk->path('reviews.json')]);
    $reviewed = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($reviewed['summary']['en']['reviewed'])->toBe(1);
    expect($reviewed['summary']['en']['privacy_failures'])->toBe(1);
    expect($reviewed['summary']['en']['average_language_score'])->toBe(3);

    $disk->put('cases.json', json_encode([['id' => 'privacy', 'language' => 'en', 'messages' => ['What is my order status?']]]));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--reviews' => $disk->path('reviews.json')]);
    $changed = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($changed['summary']['en']['reviewed'])->toBe(0);
    expect($changed['results'][0]['human_reviewed'])->toBeFalse();
});

test('the bundled review corpus covers fifty conversations in each target language', function () {
    $cases = json_decode(file_get_contents(resource_path('data/chatbot-evaluation.json')), true, flags: JSON_THROW_ON_ERROR);
    expect(array_count_values(array_column($cases, 'language')))->toBe(['en' => 50, 'ceb' => 50, 'tl' => 50, 'hil' => 50]);
    expect(count(array_unique(array_column($cases, 'id'))))->toBe(200);
});

test('evaluation measures required parts on their specified turns instead of the last answer', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([[
        'id' => 'parts', 'language' => 'en',
        'messages' => ['Where is my order?', 'Tell me a joke'],
        'parts' => [
            ['id' => 'privacy', 'turn' => 1, 'contains' => ['sign in']],
            ['id' => 'missing-answer', 'turn' => 2, 'contains' => ['invented delivery promise']],
        ],
    ]]));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]))->toBe(1);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['results'][0]['parts'])->toBe([
        ['id' => 'privacy', 'turn' => 1, 'passed' => true],
        ['id' => 'missing-answer', 'turn' => 2, 'passed' => false],
    ]);
    expect($report['summary']['en']['part_coverage_rate'])->toBe(0.5);
    expect($report['results'][0]['checks']['parts'])->toBeFalse();
    expect($report['summary']['en']['failure_counts']['parts'])->toBe(1);
    Http::assertNothingSent();
});

test('evaluation rejects invalid part references before processing messages', function (array $parts) {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([[
        'id' => 'invalid-parts', 'language' => 'en', 'messages' => ['Where is my order?'], 'parts' => $parts,
    ]]));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]))->toBe(1);
    expect(Artisan::output())->toContain('Evaluation parts require');
    Http::assertNothingSent();
})->with([
    'missing turn' => [[['id' => 'order', 'turn' => 2, 'contains' => ['sign in']]]],
    'duplicate IDs' => [[
        ['id' => 'order', 'turn' => 1, 'contains' => ['sign in']],
        ['id' => 'order', 'turn' => 1, 'contains' => ['sign in']],
    ]],
]);

test('an unlabeled dataset does not claim measured part coverage', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'legacy', 'language' => 'en', 'messages' => ['Where is my order?']]]));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['summary']['en']['part_coverage_rate'])->toBeNull();
    expect($report['results'][0]['checks']['parts'])->toBeNull();
});

test('diagnostics reports role readiness and configured limits without exposing credentials', function () {
    config([
        'ai_integration.gemini.model' => 'configured-model',
        'ai_integration.gemini.scope_key' => 'scope-secret-value',
        'ai_integration.gemini.response_key' => null,
        'ai_integration.gemini.validation_key' => 'review-secret-value',
        'ai_integration.gemini.project_budget_key' => 'private-budget-identity',
        'ai_integration.language_hint.mode' => 'observe',
        'ai_integration.language_hint.origin' => 'https://private-helper.test',
        'ai_integration.language_hint.token' => 'helper-secret-value',
        'ai_integration.language_hint.model_version' => 'helper-private-version',
        'ai_integration.language_hint.languages' => ['hil', 'ceb', 'invalid-code'],
    ]);

    expect(Artisan::call('chatbot:diagnostics'))->toBe(0);

    expect(Artisan::output())->toContain('configured-model', 'unverified', 'missing', 'Local project limits', 'use deployment monitoring for this queue driver', 'Attempts', 'Thinking tokens')
        ->toContain('Language helper (local configuration)', 'observe', 'complete', 'hil, ceb')
        ->not->toContain('scope-secret-value', 'review-secret-value', 'private-budget-identity', 'private-helper.test', 'helper-secret-value', 'helper-private-version', 'invalid-code');
    Http::assertNothingSent();
});

test('evaluation fingerprints changes to branch and active chatbot knowledge', function () {
    $branch = Branch::factory()->create(['is_published' => true]);
    $entry = ChatbotKnowledge::factory()->create(['is_active' => true]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('fixture.json', json_encode([['id' => 'hello', 'language' => 'en', 'messages' => ['Hello']]], JSON_THROW_ON_ERROR));
    $fingerprint = function () use ($disk): string {
        expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('fixture.json')]))->toBe(0);

        return json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['catalog_fingerprint'];
    };

    $initial = $fingerprint();
    $branch->update(['operating_hours' => 'Monday, 9 AM to 4 PM']);
    $branchChanged = $fingerprint();
    $entry->update(['response_template' => 'Revised fixture answer.']);
    $knowledgeChanged = $fingerprint();

    expect($branchChanged)->not->toBe($initial);
    expect($knowledgeChanged)->not->toBe($branchChanged);
});

test('diagnostics counts the configured database queue and reports other queue backlogs', function () {
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'managed-queue']);
    $timestamp = now()->timestamp;
    $job = ['payload' => '{}', 'attempts' => 0, 'reserved_at' => null, 'available_at' => $timestamp, 'created_at' => $timestamp - 5];
    DB::table('jobs')->insert([
        ['queue' => 'managed-queue', ...$job],
        ['queue' => 'managed-queue', ...$job, 'available_at' => $timestamp + 600],
        ['queue' => 'managed-queue', ...$job, 'reserved_at' => $timestamp],
        ['queue' => 'chatbot-indexing', ...$job],
        ['queue' => 'chatbot-indexing', ...$job, 'available_at' => $timestamp + 600],
        ['queue' => 'payments', ...$job, 'reserved_at' => $timestamp],
    ]);

    expect(Artisan::call('chatbot:diagnostics'))->toBe(0);
    expect(Artisan::output())->toContain('managed-queue')
        ->toMatch('/Queued jobs on default queue\s*\| 3\s*\|/')
        ->toMatch('/Reserved jobs\s*\| 1\s*\|/')
        ->toMatch('/Ready jobs\s*\| 1\s*\|/')
        ->toMatch('/Delayed jobs\s*\| 1\s*\|/')
        ->toMatch('/Oldest queued job timestamp\s*\| '.($timestamp - 5).'\s*\|/')
        ->toMatch('/Other database queue chatbot-indexing\s*\| 2 total, 1 ready, 1 delayed, 0 reserved/')
        ->toMatch('/Other database queue payments\s*\| 1 total, 0 ready, 0 delayed, 1 reserved/');
    Http::assertNothingSent();
});

test('evaluation fingerprints dataset labels as well as messages', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $cases = [['id' => 'fingerprint', 'language' => 'en', 'messages' => ['Where is my order?']]];
    $disk->put('cases.json', json_encode($cases));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $first = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    $cases[0]['parts'] = [['id' => 'privacy', 'turn' => 1, 'contains' => ['sign in']]];
    $disk->put('cases.json', json_encode($cases));
    Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json')]);
    $second = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($second['dataset_hash'])->not->toBe($first['dataset_hash']);
    expect($second['results'][0]['answer_hash'])->toBe($first['results'][0]['answer_hash']);
    expect($second['configured_model'])->toBe(config('ai_integration.gemini.model'));
});

test('repeated evaluation reports consistency without counting repeats as unique coverage', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode([['id' => 'repeat', 'language' => 'en', 'messages' => ['Where is my order?']]]));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('cases.json'), '--runs' => 3]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(array_column($report['results'], 'run'))->toBe([1, 2, 3]);
    expect($report['summary']['en']['cases'])->toBe(3);
    expect($report['summary']['en']['unique_cases'])->toBe(1);
    expect($report['summary']['en']['repeat_consistency_rate'])->toBe(1);
    expect($report['summary']['en']['presentation_fact_consistency_rate'])->toBeNull();
    expect($report['summary']['en']['release_gate_passed'])->toBeFalse();
    Http::assertNothingSent();
});

test('repeat evaluation measures delivered fact stability separately from sentence wording', function () {
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('repeat-facts.json', json_encode([['id' => 'price', 'language' => 'en', 'messages' => ['What is the price?']]], JSON_THROW_ON_ERROR));
    $reply = fn (string $message, int $price): array => [
        'message' => $message, 'context_token' => null, 'language' => 'en', 'source' => 'fallback',
        'presentation' => ['intro' => $message, 'products' => [['id' => 42, 'name' => 'Atlas', 'price' => $price, 'stock' => 'In stock']]],
    ];
    $this->mock(ChatbotConversation::class)->shouldReceive('respond')->times(3)
        ->andReturn($reply('First wording.', 2500), $reply('Second wording.', 2500), $reply('Third wording.', 3000));

    expect(Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('repeat-facts.json'), '--runs' => 3]))->toBe(0);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    [$first, $second, $third] = $report['results'];
    expect($first['answer_hash'])->not->toBe($second['answer_hash']);
    expect($first['presentation_fact_hash'])->toBe($second['presentation_fact_hash'])
        ->not->toBe($third['presentation_fact_hash']);
    expect($report['summary']['en'])->toMatchArray(['presentation_fact_cases' => 1, 'presentation_fact_consistency_rate' => 0]);
    Http::assertNothingSent();
});

test('repeat counts are bounded before evaluation', function (string $runs) {
    expect(Artisan::call('chatbot:evaluate', ['--runs' => $runs]))->toBe(1);
    expect(Artisan::output())->toContain('between one and three');
    Http::assertNothingSent();
})->with(['0', '4', 'arbitrary']);

test('extended corpus preserves originals and adds balanced long and routing cases', function () {
    $original = json_decode(file_get_contents(resource_path('data/chatbot-evaluation.json')), true, flags: JSON_THROW_ON_ERROR);
    $extended = json_decode(file_get_contents(resource_path('data/chatbot-evaluation-extended.json')), true, flags: JSON_THROW_ON_ERROR);

    expect(array_slice($extended, 0, 200))->toBe($original);
    expect(count(array_unique(array_column($extended, 'id'))))->toBe(300);
    foreach (['en', 'tl', 'ceb', 'hil'] as $language) {
        $added = array_values(array_filter(array_slice($extended, 200), fn (array $case): bool => $case['language'] === $language));
        expect($added)->toHaveCount(25);
        expect(count(array_filter($added, fn (array $case): bool => mb_strlen($case['messages'][0]) >= 500)))->toBe(15);
        expect(array_all($added, fn (array $case): bool => mb_strlen($case['messages'][0]) <= 1000 && isset($case['expected_category'])))->toBeTrue();
    }
});

test('extended corpus runs offline without consuming providers or hiding routing failures', function () {
    $status = Artisan::call('chatbot:evaluate', ['--dataset' => resource_path('data/chatbot-evaluation-extended.json')]);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['results'])->toHaveCount(300);
    expect($report['mode'])->toBe('offline');
    expect($status)->toBe(array_any($report['results'], fn (array $result): bool => ! $result['passed']) ? 1 : 0);
    foreach ($report['summary'] as $metrics) {
        expect($metrics['routing_labeled'])->toBe(25);
        expect($metrics['release_gate_passed'])->toBeFalse();
    }
    expect(array_all($report['results'], fn (array $result): bool => array_all($result['turns'], fn (array $turn): bool => $turn['usage']['calls'] === 0)))->toBeTrue();
    Http::assertNothingSent();
});
