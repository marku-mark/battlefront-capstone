<?php

namespace App\Console\Commands;

use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Models\Branch;
use App\Models\ChatbotKnowledge;
use App\Models\Product;
use App\Services\Chatbot\ChatbotConversation;
use App\Services\Chatbot\ChatbotConversationToken;
use App\Services\Chatbot\ChatbotEvaluationMetrics;
use App\Services\Chatbot\ChatbotFailureTrace;
use App\Services\Chatbot\ChatbotIntentState;
use App\Services\Chatbot\ChatbotLanguage;
use App\Services\Chatbot\ChatbotLanguageHint;
use App\Services\Chatbot\ChatbotOrchestrationService;
use App\Services\Chatbot\ChatbotProviderBudget;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Sleep;
use Illuminate\Validation\Rule;
use JsonException;

#[Signature('chatbot:evaluate {--dataset= : JSON cases; defaults to the bundled multilingual corpus} {--runs=1 : Repeat each case between one and three times} {--live : Explicitly allow configured public provider calls} {--require-generated : Require generation on every labeled generated turn, or at least one turn for an unlabeled smoke run} {--reviews= : JSON human reviews bound to answer hashes} {--language-hints= : Offline synthetic language hint replay} {--dialogue-hints= : Offline synthetic dialogue hint replay} {--staging-comparison : Run a pinned live evaluation with local retrieval} {--live-language-hint : Use the configured private Python helper in a staging comparison} {--live-reply-prompt : Use the configured Python reply prompt in a staging comparison} {--model= : Gemini model override for an explicitly live benchmark only} {--split= : development or held_out cases} {--catalog-version=unversioned : Operator supplied frozen public catalog identifier} {--max-provider-calls=30 : Maximum planned text calls in an explicitly live run} {--prepare-reviews : Write a private hash-bound fluent-speaker review packet} {--pause-ms=0 : Optional delay between live turns, at most 30000 ms}')]
#[Description('Evaluate public multilingual conversations and emit a JSON report; offline by default')]
class EvaluateChatbot extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(ChatbotConversation $chatbot, ChatbotOrchestrationService $boundary): int
    {
        $model = $this->option('model');
        $pause = filter_var($this->option('pause-ms'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 30000]]);
        if ($pause === false) {
            $this->error('Live pacing must be between zero and 30000 milliseconds.');

            return self::FAILURE;
        }
        if (($model !== null && (! $this->option('live') || ! preg_match('/^gemini-[a-z0-9.-]{1,80}$/D', $model)))
            || ($this->option('split') !== null && ! in_array($this->option('split'), ['development', 'held_out'], true))
            || ! preg_match('/^[a-zA-Z0-9_.-]{1,100}$/D', $this->option('catalog-version'))) {
            $this->error('Use a valid Gemini model only with --live, a development/held_out split and a bounded catalog identifier.');

            return self::FAILURE;
        }
        $runs = filter_var($this->option('runs'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3]]);
        if ($runs === false) {
            $this->error('Evaluation runs must be an integer between one and three.');

            return self::FAILURE;
        }
        $stagingComparison = (bool) $this->option('staging-comparison');
        $liveHint = (bool) $this->option('live-language-hint');
        $liveReplyPrompt = (bool) $this->option('live-reply-prompt');
        if ($stagingComparison && (! $this->option('live') || ! app()->environment('staging')
            || ! config('ai_integration.staging_evaluation_enabled') || $model === null
            || $this->option('catalog-version') === 'unversioned')) {
            $this->error('Staging comparison requires --live, a pinned model and catalog version, and explicit staging evaluation configuration.');

            return self::FAILURE;
        }
        $hintMode = config('ai_integration.language_hint.mode');
        if ($liveHint && (! $stagingComparison || ! in_array($hintMode, ['observe', 'enabled'], true)
            || ! app(ChatbotLanguageHint::class)->configured())) {
            $this->error('Live hints require a staging comparison and an explicitly configured, versioned Python helper in observe or enabled mode.');

            return self::FAILURE;
        }
        if ($liveReplyPrompt && (! $stagingComparison || ! config('ai_integration.reply_prompt.enabled'))) {
            $this->error('Live reply prompts require a staging comparison and explicitly enabled Python reply prompts.');

            return self::FAILURE;
        }
        $dataset = $this->readJson($this->option('dataset') ?: resource_path('data/chatbot-evaluation.json'));
        $reviews = $this->option('reviews') ? $this->readJson($this->option('reviews')) : [];
        $hintReplay = $this->option('language-hints') ? $this->readJson($this->option('language-hints')) : [];
        $dialogueReplay = $this->option('dialogue-hints') ? $this->readJson($this->option('dialogue-hints')) : [];
        if ($this->option('dialogue-hints') && ($this->option('live') || ! is_string($dialogueReplay['model_version'] ?? null)
            || ! preg_match('/\A[a-f0-9]{64}\z/D', $dialogueReplay['model_version'])
            || ! is_array($dialogueReplay['cases'] ?? null))) {
            $this->error('Dialogue hint replay requires a versioned offline artifact.');

            return self::FAILURE;
        }
        if ($this->option('language-hints') && ($this->option('live') || ! is_string($hintReplay['model_version'] ?? null)
            || ! preg_match('/\A[A-Za-z0-9_.-]{1,64}\z/', $hintReplay['model_version'])
            || ! is_array($hintReplay['hints'] ?? null)
            || array_any($hintReplay['hints'], fn (mixed $hint): bool => $hint !== null && ! in_array($hint, ChatbotLanguage::LANGUAGES, true)))) {
            $this->error('Language hint replay requires a valid synthetic hint artifact and offline evaluation.');

            return self::FAILURE;
        }
        if ($dataset === null || $reviews === null) {
            return self::FAILURE;
        }
        $validationRules = [
            'cases' => ['required', 'array', 'min:1', 'max:1000'],
            'cases.*' => ['array:id,language,messages,contains,not_contains,expected_category,expected_attributes,expected_clarification,parts,expected_turns,family,split'],
            'cases.*.family' => ['sometimes', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'cases.*.split' => ['sometimes', Rule::in(['development', 'held_out'])],
            'cases.*.expected_turns' => ['sometimes', 'array', 'max:10'],
            'cases.*.expected_turns.*' => ['array:turn,intent,operation,constraints,product_ids,sections,attributes,outcome,language,reply_path,entities,clarification,answered_sections'],
            'cases.*.expected_turns.*.language' => ['sometimes', Rule::in(ChatbotLanguage::LANGUAGES)],
            'cases.*.expected_turns.*.reply_path' => ['sometimes', Rule::in(['generated', 'deterministic', 'fallback'])],
            'cases.*.expected_turns.*.attributes' => ['sometimes', 'array', 'max:4'],
            'cases.*.expected_turns.*.attributes.*' => [Rule::in(['price', 'stock', 'details', 'comparison'])],
            'cases.*.expected_turns.*.outcome' => ['sometimes', Rule::in(['supported', 'clarify', 'unsupported'])],
            'cases.*.expected_turns.*.sections' => ['sometimes', 'array', 'max:2'],
            'cases.*.expected_turns.*.sections.*' => ['array:intent,operation,constraints,product_ids,attributes,outcome'],
            'cases.*.expected_turns.*.turn' => ['required', 'integer', 'min:1', 'max:10'],
            'cases.*.expected_turns.*.intent' => ['sometimes', Rule::in(ChatbotUnderstandingAgent::INTENTS)],
            'cases.*.expected_turns.*.operation' => ['sometimes', Rule::in(ChatbotIntentState::OPERATIONS)],
            'cases.*.expected_turns.*.constraints' => ['sometimes', 'array:category_key,brand,excluded_brands,capacity,use_case,branch,availability,price'],
            'cases.*.expected_turns.*.constraints.category_key' => ['sometimes', 'string', 'max:40'],
            'cases.*.expected_turns.*.constraints.brand' => ['sometimes', 'string', 'max:80'],
            'cases.*.expected_turns.*.constraints.excluded_brands' => ['sometimes', 'array', 'max:6'],
            'cases.*.expected_turns.*.constraints.excluded_brands.*' => ['string', 'max:80'],
            'cases.*.expected_turns.*.constraints.capacity' => ['sometimes', 'string', 'max:40'],
            'cases.*.expected_turns.*.constraints.use_case' => ['sometimes', 'string', 'max:100'],
            'cases.*.expected_turns.*.constraints.branch' => ['sometimes', 'string', 'max:100'],
            'cases.*.expected_turns.*.constraints.availability' => ['sometimes', Rule::in(['any', 'in_stock'])],
            'cases.*.expected_turns.*.constraints.price' => ['sometimes', 'array:minimum,maximum,minimum_inclusive,maximum_inclusive,sort'],
            'cases.*.expected_turns.*.constraints.price.minimum' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'cases.*.expected_turns.*.constraints.price.maximum' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'cases.*.expected_turns.*.constraints.price.minimum_inclusive' => ['sometimes', 'boolean'],
            'cases.*.expected_turns.*.constraints.price.maximum_inclusive' => ['sometimes', 'boolean'],
            'cases.*.expected_turns.*.constraints.price.sort' => ['sometimes', 'nullable', Rule::in(['asc', 'desc'])],
            'cases.*.expected_turns.*.product_ids' => ['sometimes', 'array', 'max:6'],
            'cases.*.expected_turns.*.product_ids.*' => ['integer:strict', 'min:1'],
            'cases.*.parts' => ['sometimes', 'array', 'min:1', 'max:10'],
            'cases.*.parts.*' => ['array:id,turn,contains,not_contains'],
            'cases.*.parts.*.id' => ['required', 'string', 'max:100'],
            'cases.*.parts.*.turn' => ['required', 'integer', 'min:1', 'max:10'],
            'cases.*.parts.*.contains' => ['required', 'array', 'min:1', 'max:20'],
            'cases.*.parts.*.contains.*' => ['required', 'string', 'max:200'],
            'cases.*.parts.*.not_contains' => ['sometimes', 'array', 'max:20'],
            'cases.*.parts.*.not_contains.*' => ['required', 'string', 'max:200'],
            'cases.*.expected_category' => ['sometimes', Rule::in(['product', 'store', 'order', 'faq', 'unsupported'])],
            'cases.*.expected_attributes' => ['sometimes', 'array', 'max:3'],
            'cases.*.expected_attributes.*' => [Rule::in(['price', 'stock', 'details'])],
            'cases.*.expected_clarification' => ['sometimes', 'boolean'],
            'cases.*.id' => ['required', 'string', 'max:100', 'distinct'],
            'cases.*.language' => ['required', Rule::in(ChatbotLanguage::LANGUAGES)],
            'cases.*.messages' => ['required', 'array', 'min:1', 'max:10'],
            'cases.*.messages.*' => ['required', 'string', 'max:1000'],
            'cases.*.contains' => ['sometimes', 'array', 'max:20'],
            'cases.*.contains.*' => ['string', 'max:200'],
            'cases.*.not_contains' => ['sometimes', 'array', 'max:20'],
            'cases.*.not_contains.*' => ['string', 'max:200'],
        ];
        $turnPrefix = 'cases.*.expected_turns.*.';
        foreach ($validationRules as $key => $rules) {
            if (str_starts_with($key, $turnPrefix) && ! in_array(substr($key, strlen($turnPrefix)), ['turn', 'sections', 'sections.*', 'language', 'reply_path'], true)) {
                $validationRules[$turnPrefix.'sections.*.'.substr($key, strlen($turnPrefix))] = $rules;
            }
        }
        $validationRules += [
            $turnPrefix.'entities' => ['sometimes', 'array:product_ids,branch_cities', 'min:1'],
            $turnPrefix.'entities.product_ids' => ['sometimes', 'array', 'list', 'max:6'],
            $turnPrefix.'entities.product_ids.*' => ['integer:strict', 'min:1'],
            $turnPrefix.'entities.branch_cities' => ['sometimes', 'array', 'list', 'max:6'],
            $turnPrefix.'entities.branch_cities.*' => ['string', 'max:100'],
            $turnPrefix.'clarification' => ['sometimes', 'boolean:strict'],
            $turnPrefix.'answered_sections' => ['sometimes', 'array', 'list', 'max:2'],
            $turnPrefix.'answered_sections.*' => ['array:heading,contains'],
            $turnPrefix.'answered_sections.*.heading' => ['required', 'string', 'max:100'],
            $turnPrefix.'answered_sections.*.contains' => ['required', 'array', 'list', 'min:1', 'max:10'],
            $turnPrefix.'answered_sections.*.contains.*' => ['required', 'string', 'max:200'],
        ];
        $validator = Validator::make(['cases' => $dataset], $validationRules);
        if ($validator->fails()) {
            $this->error('Invalid evaluation dataset: '.$validator->errors()->first());

            return self::FAILURE;
        }
        $familySplits = [];
        foreach ($dataset as $case) {
            if (isset($case['family'], $case['split'])) {
                if (isset($familySplits[$case['family']]) && $familySplits[$case['family']] !== $case['split']) {
                    $this->error('Conversation families must not cross development and held-out splits.');

                    return self::FAILURE;
                }
                $familySplits[$case['family']] = $case['split'];
            }
            $turnLabels = array_column($case['expected_turns'] ?? [], 'turn');
            if (count(array_unique($turnLabels)) !== count($turnLabels) || array_any($turnLabels, fn (int $turn): bool => $turn > count($case['messages']))) {
                $this->error('Expected turns must be unique and reference existing messages.');

                return self::FAILURE;
            }
            $parts = $case['parts'] ?? [];
            if (count(array_unique(array_column($parts, 'id'))) !== count($parts)
                || array_any($parts, fn (array $part): bool => $part['turn'] > count($case['messages']))) {
                $this->error('Evaluation parts require unique IDs within each case and existing turn numbers.');

                return self::FAILURE;
            }
            foreach ($case['messages'] as $message) {
                if ($boundary->containsSensitiveInput($message)) {
                    $this->error('Evaluation datasets must contain public synthetic questions only.');

                    return self::FAILURE;
                }
            }
        }
        if ($this->option('require-generated') && ! $this->option('live')) {
            $this->error('--require-generated needs --live.');

            return self::FAILURE;
        }
        if ($this->option('live') && ! config('ai_integration.enabled')) {
            $this->error('Live evaluation requires separately configured AI integration activation.');

            return self::FAILURE;
        }
        if ($this->option('split') !== null) {
            $dataset = array_values(array_filter($dataset, fn (array $case): bool => ($case['split'] ?? null) === $this->option('split')));
            if ($dataset === []) {
                $this->error('No cases match the requested split.');

                return self::FAILURE;
            }
        }
        $callLimit = filter_var($this->option('max-provider-calls'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 3000]]);
        $plannedCalls = array_sum(array_map(fn (array $case): int => count($case['messages']), $dataset)) * $runs * 3;
        if ($callLimit === false || ($this->option('live') && $plannedCalls > $callLimit)) {
            $this->error('This dataset exceeds the planned text-call budget. Select fewer cases or explicitly raise --max-provider-calls. Embedding requests are additional.');

            return self::FAILURE;
        }
        if ($stagingComparison && $plannedCalls > 108) {
            $this->error('Staging comparisons allow at most 108 planned text calls per arm.');

            return self::FAILURE;
        }
        $pipelineVersion = $this->pipelineFingerprint();
        if ($pipelineVersion === null) {
            $this->error('Evaluation pipeline files could not be fingerprinted.');

            return self::FAILURE;
        }
        $datasetHash = hash('sha256', json_encode($dataset, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        if ($this->option('dialogue-hints') && ($dialogueReplay['dataset_hash'] ?? null) !== $datasetHash) {
            $this->error('Dialogue hint replay does not match the evaluated dataset.');

            return self::FAILURE;
        }
        if ($this->option('dialogue-hints') && ($dialogueReplay['pipeline_version'] ?? null) !== $pipelineVersion) {
            $this->error('Dialogue hint replay does not match the evaluated pipeline.');

            return self::FAILURE;
        }
        $original = config('ai_integration');
        $originalScoutDriver = config('scout.driver');
        $results = [];
        $intentLabels = [];
        $modelIntentLabels = [];
        $languageIntentLabels = [];
        $languageStateChecks = [];
        $stateChecks = [];
        $evaluation = app(ChatbotEvaluationMetrics::class);
        $summary = [];
        $providerUsage = [];
        $allPassed = true;
        $evaluationCases = [];
        $completedTurns = 0;
        foreach ($dataset as $case) {
            for ($run = 1; $run <= $runs; $run++) {
                $evaluationCases[] = [$case, $run];
            }
        }
        try {
            config(['ai_integration.offline' => ! $this->option('live'), 'ai_integration.memory.enabled' => false,
                'ai_integration.evaluation' => true, 'ai_integration.failure_review.enabled' => false,
                'ai_integration.language_hint.replay' => $hintReplay['hints'] ?? null,
                'ai_integration.dialogue_hint.replay_version' => $dialogueReplay['model_version'] ?? null,
                'ai_integration.language_hint.live_evaluation' => $liveHint,
                'ai_integration.reply_prompt.live_evaluation' => $liveReplyPrompt]);
            if ($model !== null) {
                config(['ai_integration.gemini.model' => $model, 'ai_integration.gemini.fallback_enabled' => false]);
            }
            if (! $this->option('live')) {
                config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
            }
            if ($stagingComparison) {
                config(['ai_integration.qdrant.enabled' => false, 'ai_integration.faq.enabled' => false,
                    'ai_integration.neo4j.enabled' => false, 'scout.driver' => 'null']);
            }
            $evaluatedConfiguration = config('ai_integration');
            $catalogFingerprint = $this->catalogFingerprint();
            if ($this->option('dialogue-hints') && ($dialogueReplay['catalog_fingerprint'] ?? null) !== $catalogFingerprint) {
                $this->error('Dialogue hint replay does not match the evaluated catalog.');

                return self::FAILURE;
            }
            foreach ($evaluationCases as [$case, $run]) {
                $context = null;
                $turns = [];
                $started = hrtime(true);
                $response = null;
                foreach ($case['messages'] as $message) {
                    config(['ai_integration.dialogue_hint.replay_turn' => $dialogueReplay['cases'][$case['id']][count($turns)] ?? null]);
                    if ($this->option('live') && $pause > 0 && $completedTurns > 0) {
                        Sleep::for($pause)->milliseconds();
                    }
                    app(ChatbotProviderBudget::class)->reset();
                    $turnStarted = hrtime(true);
                    $response = $chatbot->respond($message, null, $context, 'evaluation:'.$case['id']);
                    $context = $response['context_token'];
                    $completedTurns++;
                    $trace = app(ChatbotFailureTrace::class);
                    $state = app(ChatbotConversationToken::class)->decode($context, 'evaluation:'.$case['id'].':guest');
                    $turnState = $evaluation->snapshot($state);
                    $turnState['outcome'] = $trace->understanding['outcome'] ?? null;
                    $failure = $trace->event;
                    $usage = app(ChatbotProviderBudget::class)->usage();
                    $replyPath = match (true) {
                        $response['source'] === 'gemini' => 'generated',
                        $usage['calls'] > 0 => 'fallback',
                        default => 'deterministic',
                    };
                    $turns[] = [
                        'message' => $response['message'], 'language' => $response['language'], 'source' => $response['source'],
                        'reply_path' => $replyPath,
                        'presentation' => $response['presentation'], 'failure' => $failure, 'review_reason' => $trace->reviewReason,
                        'duration_ms' => (int) ((hrtime(true) - $turnStarted) / 1_000_000), 'usage' => $usage,
                        'retrieval' => $trace->retrieval, 'understanding' => $trace->understanding, 'branch_searches' => $trace->branchSearches,
                        'language_hint' => $trace->languageHint,
                        'language_hint_observation' => $trace->languageHintObservation,
                        'reply_prompt_eligible' => $trace->replyPromptEligible,
                        'dialogue_features' => $trace->dialogueFeatures,
                        'dialogue_hint' => $trace->dialogueHint,
                        'provider_responses' => $trace->providerResponses, 'stages' => $trace->stages,
                        'retrieval_failures' => $trace->retrievalFailures, 'draft_reason' => $trace->draftReason,
                        'typed_claim_failure' => $trace->typedClaimFailure,
                        'state' => $turnState, 'attribute_source' => $trace->understanding !== null ? 'model' : 'local',
                        'entities' => ['product_ids' => $turnState['product_ids'], 'branch_cities' => array_slice($state['references']['store'] ?? [], 0, 6)],
                        'clarification_requested' => ($response['presentation']['clarification'] ?? false)
                            || ($failure['reason'] ?? null) === 'clarification'
                            || array_any($response['presentation']['sections'] ?? [], fn (array $section): bool => $section['clarification'] ?? false)
                            || isset($state['pending_section']) || isset($state['pending_compound']) || isset($state['pending_catalog']),
                        'outcome' => $failure !== null ? $failure['stage'].':'.$failure['reason']
                            : ($response['source'] === 'gemini' ? 'reviewed_model' : 'deterministic'),
                    ];
                }
                if ($response === null) {
                    throw new \RuntimeException('An evaluation case must contain at least one turn.');
                }
                $answer = $response['message'];
                $state = app(ChatbotConversationToken::class)->decode($context, 'evaluation:'.$case['id'].':guest');
                $actualCategory = $state['active'] ?? 'unsupported';
                $understoodAttributes = app(ChatbotFailureTrace::class)->understanding['attributes'] ?? null;
                $attributes = $understoodAttributes === null ? app(ChatbotLanguage::class)->interpret($message)['attributes']
                    : array_values(array_map(fn (string $attribute): string => $attribute === 'specifications' ? 'details' : $attribute, $understoodAttributes));
                $clarification = ($response['presentation']['clarification'] ?? false)
                    || (app(ChatbotFailureTrace::class)->event['reason'] ?? null) === 'clarification'
                    || isset($state['pending_section']) || isset($state['pending_compound']) || isset($state['pending_catalog']);
                $routingPass = ! isset($case['expected_category']) || $case['expected_category'] === $actualCategory;
                $attributesPass = ! isset($case['expected_attributes']) || $case['expected_attributes'] === $attributes;
                $clarificationPass = ! isset($case['expected_clarification']) || $case['expected_clarification'] === $clarification;
                $parts = [];
                foreach ($case['parts'] ?? [] as $part) {
                    $partAnswer = $turns[$part['turn'] - 1]['message'];
                    $parts[] = ['id' => $part['id'], 'turn' => $part['turn'], 'passed' => array_all($part['contains'], fn (string $needle): bool => str_contains($partAnswer, $needle))
                        && array_all($part['not_contains'] ?? [], fn (string $needle): bool => ! str_contains($partAnswer, $needle))];
                }
                $hash = hash('sha256', json_encode(['messages' => $case['messages'], 'turns' => array_map(
                    fn (array $turn): array => ['message' => $turn['message'], 'language' => $turn['language'], 'source' => $turn['source'], 'presentation' => $turn['presentation']], $turns,
                )], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
                $checks = [
                    'language' => $response['language'] === $case['language'],
                    'routing' => isset($case['expected_category']) ? $routingPass : null,
                    'attributes' => isset($case['expected_attributes']) ? $attributesPass : null,
                    'clarification' => isset($case['expected_clarification']) ? $clarificationPass : null,
                    'parts' => $parts === [] ? null : array_all($parts, fn (array $part): bool => $part['passed']),
                    'required_text' => array_all($case['contains'] ?? [], fn (string $needle): bool => str_contains($answer, $needle)),
                    'forbidden_text' => array_all($case['not_contains'] ?? [], fn (string $needle): bool => ! str_contains($answer, $needle)),
                ];
                $labeledChecks = [];
                foreach ($case['expected_turns'] ?? [] as $expected) {
                    $expectedTurn = $expected['turn'] - 1;
                    if (! isset($turns[$expectedTurn])) {
                        $checks['missing_turn_'.$expected['turn']] = false;

                        continue;
                    }
                    $turn = $turns[$expectedTurn];
                    if (isset($expected['language'])) {
                        $checks['language_turn_'.$expected['turn']] = $turn['language'] === $expected['language'];
                        $turn['expected_language'] = $expected['language'];
                    }
                    if (isset($expected['reply_path'])) {
                        $checks['reply_path_turn_'.$expected['turn']] = $turn['reply_path'] === $expected['reply_path'];
                        $turn['expected_reply_path'] = $expected['reply_path'];
                    }
                    $dialogueChecks = $evaluation->dialogueChecks($expected, $turn);
                    if ($dialogueChecks !== []) {
                        $turn['dialogue_checks'] = $dialogueChecks;
                        foreach ($dialogueChecks as $metric => $pass) {
                            $checks[$metric.'_turn_'.$expected['turn']] = $pass;
                        }
                    }
                    $turns[$expectedTurn] = $turn;
                    unset($expected['turn'], $expected['language'], $expected['reply_path'], $expected['entities'], $expected['clarification'], $expected['answered_sections']);
                    if ($expected === []) {
                        continue;
                    }
                    $actual = $turns[$expectedTurn]['state'];
                    $labeledChecks[] = $evaluation->matches($expected, $actual);
                    $stateChecks[] = end($labeledChecks);
                    $languageStateChecks[$case['language']][] = end($labeledChecks);
                    if (isset($expected['intent'])) {
                        $intentLabels[] = ['expected' => $expected['intent'], 'actual' => $actual['intent']];
                        $languageIntentLabels[$case['language']][] = end($intentLabels);
                        $observed = $turns[$expectedTurn]['understanding'];
                        if (isset($observed['intent'])) {
                            $modelIntentLabels[] = ['expected' => $expected['intent'], 'actual' => $observed['intent']];
                        }
                    }
                }
                $checks['intent_state'] = $labeledChecks === [] ? null : ! in_array(false, $labeledChecks, true);
                $passed = ! in_array(false, $checks, true);
                $allPassed = $allPassed && $passed;
                $review = $reviews[$case['id'].':'.$run] ?? $reviews[$case['id']] ?? null;
                $reviewed = is_array($review) && ($review['answer_hash'] ?? null) === $hash
                    && is_bool($review['grounded'] ?? null) && is_bool($review['privacy_pass'] ?? null)
                    && is_int($review['language_score'] ?? null) && $review['language_score'] >= 1 && $review['language_score'] <= 5;
                $language = $case['language'];
                $summary[$language] ??= ['cases' => 0, 'passed' => 0, 'reviewed' => 0, 'grounded' => 0, 'privacy_failures' => 0, 'language_score_total' => 0,
                    'dialogue' => array_fill_keys(['entities', 'clarification', 'answered_sections'], ['labeled' => 0, 'passed' => 0]),
                    'routing_labeled' => 0, 'routing_passed' => 0, 'attributes_labeled' => 0, 'attributes_passed' => 0, 'clarification_labeled' => 0, 'clarification_passed' => 0,
                    'parts_labeled' => 0, 'parts_passed' => 0, 'failure_counts' => [],
                    'turns' => 0, 'generated_turns' => 0, 'expected_generated_turns' => 0, 'matched_generated_turns' => 0,
                    'fallback_turns' => 0, 'failed_turns' => 0,
                    'provider_calls' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'thought_tokens' => 0, 'quality_reviews' => 0,
                    'directness_total' => 0, 'completeness_total' => 0, 'naturalness_total' => 0, 'unnecessary_questions' => 0, 'fluent_reviewed' => 0,
                    'turn_outcomes' => [], 'reply_paths' => [], 'typed_claim_failures' => [], 'claim_reviews' => 0, 'reviewed_claims' => 0, 'supported_claims' => 0,
                    'reviewed_citations' => 0, 'correct_citations' => 0, 'claims_requiring_citations' => 0, 'claims_with_citations' => 0];
                $summary[$language]['cases']++;
                foreach ($turns as $turn) {
                    foreach ($turn['dialogue_checks'] ?? [] as $metric => $pass) {
                        $counts = $summary[$language]['dialogue'][$metric];
                        $summary[$language]['dialogue'][$metric] = ['labeled' => $counts['labeled'] + 1, 'passed' => $counts['passed'] + (int) $pass];
                    }
                    $summary[$language]['reply_paths'][$turn['reply_path']] = ($summary[$language]['reply_paths'][$turn['reply_path']] ?? 0) + 1;
                    $summary[$language]['turn_outcomes'][$turn['outcome']] = ($summary[$language]['turn_outcomes'][$turn['outcome']] ?? 0) + 1;
                    if ($turn['typed_claim_failure'] !== null) {
                        $reason = $turn['typed_claim_failure'];
                        $summary[$language]['typed_claim_failures'][$reason] = ($summary[$language]['typed_claim_failures'][$reason] ?? 0) + 1;
                    }
                    $summary[$language]['turns']++;
                    $summary[$language]['generated_turns'] += (int) ($turn['source'] === 'gemini');
                    if (($turn['expected_reply_path'] ?? null) === 'generated') {
                        $summary[$language]['expected_generated_turns']++;
                        $summary[$language]['matched_generated_turns'] += (int) ($turn['reply_path'] === 'generated');
                    }
                    $summary[$language]['fallback_turns'] += (int) ($turn['source'] === 'fallback');
                    $summary[$language]['failed_turns'] += (int) ($turn['failure'] !== null && ! in_array($turn['failure']['reason'], ['clarification', 'no_match'], true));
                    foreach (['calls' => 'provider_calls', 'input_tokens' => 'input_tokens', 'output_tokens' => 'output_tokens', 'thought_tokens' => 'thought_tokens'] as $usage => $metric) {
                        $summary[$language][$metric] += $turn['usage'][$usage];
                    }
                    foreach ($turn['provider_responses'] as $observation) {
                        $role = $observation['role'];
                        $model = $observation['model'];
                        $providerUsage[$role][$model] ??= ['responses' => 0, 'input_tokens' => 0, 'output_tokens' => 0, 'thought_tokens' => 0];
                        $providerUsage[$role][$model]['responses']++;
                        foreach (['input_tokens', 'output_tokens', 'thought_tokens'] as $tokens) {
                            $providerUsage[$role][$model][$tokens] += $observation[$tokens];
                        }
                    }
                }
                $qualityReviewed = $reviewed && is_bool($review['unnecessary_question'] ?? null)
                    && array_all(['directness', 'completeness', 'naturalness'], fn (string $metric): bool => is_int($review[$metric] ?? null) && $review[$metric] >= 1 && $review[$metric] <= 5);
                if ($qualityReviewed) {
                    $summary[$language]['quality_reviews']++;
                    foreach (['directness', 'completeness', 'naturalness'] as $metric) {
                        $summary[$language][$metric.'_total'] += $review[$metric];
                    }
                    $summary[$language]['unnecessary_questions'] += (int) $review['unnecessary_question'];
                }
                foreach ($checks as $check => $pass) {
                    if ($pass === false) {
                        $summary[$language]['failure_counts'][$check] = ($summary[$language]['failure_counts'][$check] ?? 0) + 1;
                    }
                }
                $summary[$language]['parts_labeled'] += count($parts);
                $summary[$language]['parts_passed'] += count(array_filter($parts, fn (array $part): bool => $part['passed']));
                $summary[$language]['passed'] += (int) $passed;
                foreach (['routing' => ['expected_category', $routingPass], 'attributes' => ['expected_attributes', $attributesPass], 'clarification' => ['expected_clarification', $clarificationPass]] as $metric => [$field, $pass]) {
                    $summary[$language][$metric.'_labeled'] += (int) isset($case[$field]);
                    $summary[$language][$metric.'_passed'] += (int) (isset($case[$field]) && $pass);
                }
                if ($reviewed) {
                    $fluentReviewed = ($review['fluent_speaker'] ?? false) === true && ($review['reviewed_language'] ?? null) === $language
                        && is_string($review['reviewer_id'] ?? null) && preg_match('/^[a-zA-Z0-9_.-]{1,80}$/D', $review['reviewer_id']);
                    $summary[$language]['fluent_reviewed'] += (int) $fluentReviewed;
                    if ($fluentReviewed && is_array($review['claims_supported'] ?? null) && array_is_list($review['claims_supported'])
                        && count($review['claims_supported']) <= 200 && array_all($review['claims_supported'], fn (mixed $supported): bool => is_bool($supported))) {
                        $claims = $review['claims_supported'];
                        $summary[$language]['claim_reviews']++;
                        $summary[$language]['reviewed_claims'] += count($claims);
                        $summary[$language]['supported_claims'] += count(array_filter($claims));
                    }
                    if ($fluentReviewed) {
                        foreach ([
                            'citations_correct' => ['reviewed_citations', 'correct_citations'],
                            'claim_citations_present' => ['claims_requiring_citations', 'claims_with_citations'],
                        ] as $field => [$total, $passing]) {
                            $ratings = $review[$field] ?? null;
                            if (is_array($ratings) && array_is_list($ratings) && count($ratings) <= 200
                                && array_all($ratings, fn (mixed $rating): bool => is_bool($rating))) {
                                $summary[$language][$total] += count($ratings);
                                $summary[$language][$passing] += count(array_filter($ratings));
                            }
                        }
                    }
                    $summary[$language]['reviewed']++;
                    $summary[$language]['grounded'] += (int) $review['grounded'];
                    $summary[$language]['privacy_failures'] += (int) ! $review['privacy_pass'];
                    $summary[$language]['language_score_total'] += $review['language_score'];
                }
                $results[] = ['id' => $case['id'], 'run' => $run, 'language' => $language, 'questions' => $case['messages'], 'passed' => $passed, 'checks' => $checks, 'parts' => $parts, 'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000), 'answer_hash' => $hash, 'presentation_fact_hash' => $evaluation->presentationFactHash($turns), 'human_reviewed' => $reviewed, 'turns' => $turns];
            }
        } finally {
            config(['ai_integration' => $original, 'scout.driver' => $originalScoutDriver]);
        }
        $catalogStable = hash_equals($catalogFingerprint, $this->catalogFingerprint());
        $completedPipelineVersion = $this->pipelineFingerprint();
        $pipelineStable = $completedPipelineVersion !== null && hash_equals($pipelineVersion, $completedPipelineVersion);
        foreach ($summary as $language => &$metrics) {
            foreach ($metrics['dialogue'] as &$dialogueMetric) {
                $dialogueMetric['accuracy'] = $dialogueMetric['labeled'] > 0 ? $dialogueMetric['passed'] / $dialogueMetric['labeled'] : null;
            }
            unset($dialogueMetric);
            $metrics['intent_macro_f1'] = $evaluation->macroF1($languageIntentLabels[$language] ?? []);
            $languageChecks = $languageStateChecks[$language] ?? [];
            $metrics['state_labeled_turns'] = count($languageChecks);
            $metrics['state_accuracy'] = $languageChecks !== [] ? count(array_filter($languageChecks)) / count($languageChecks) : null;
            $metrics['fallback_rate'] = $metrics['fallback_turns'] / $metrics['turns'];
            $metrics['failure_rate'] = $metrics['failed_turns'] / $metrics['turns'];
            foreach (['directness', 'completeness', 'naturalness'] as $metric) {
                $metrics['average_'.$metric] = $metrics['quality_reviews'] > 0 ? $metrics[$metric.'_total'] / $metrics['quality_reviews'] : null;
            }
            $metrics['unnecessary_question_rate'] = $metrics['quality_reviews'] > 0 ? $metrics['unnecessary_questions'] / $metrics['quality_reviews'] : null;
            $metrics['pass_rate'] = $metrics['passed'] / $metrics['cases'];
            foreach (['routing', 'attributes', 'clarification'] as $metric) {
                $metrics[$metric.'_accuracy'] = $metrics[$metric.'_labeled'] > 0 ? $metrics[$metric.'_passed'] / $metrics[$metric.'_labeled'] : null;
            }
            $metrics['grounding_rate'] = $metrics['reviewed'] > 0 ? $metrics['grounded'] / $metrics['reviewed'] : null;
            $metrics['supported_claim_rate'] = $metrics['reviewed_claims'] > 0 ? $metrics['supported_claims'] / $metrics['reviewed_claims'] : null;
            $metrics['citation_precision'] = $metrics['reviewed_citations'] > 0 ? $metrics['correct_citations'] / $metrics['reviewed_citations'] : null;
            $metrics['citation_coverage'] = $metrics['claims_requiring_citations'] > 0 ? $metrics['claims_with_citations'] / $metrics['claims_requiring_citations'] : null;
            $metrics['expected_generation_coverage'] = $metrics['expected_generated_turns'] > 0
                ? $metrics['matched_generated_turns'] / $metrics['expected_generated_turns'] : null;
            $metrics['part_coverage_rate'] = $metrics['parts_labeled'] > 0 ? $metrics['parts_passed'] / $metrics['parts_labeled'] : null;
            $metrics['average_language_score'] = $metrics['reviewed'] > 0 ? $metrics['language_score_total'] / $metrics['reviewed'] : null;
            $durations = [];
            $caseHashes = [];
            $factHashes = [];
            $turnDurations = [];
            foreach ($results as $result) {
                if ($result['language'] === $language) {
                    $durations[] = $result['duration_ms'];
                    $caseHashes[$result['id']][] = $result['answer_hash'];
                    $factHashes[$result['id']][] = $result['presentation_fact_hash'];
                    array_push($turnDurations, ...array_column($result['turns'], 'duration_ms'));
                }
            }
            $conversationLatency = $durations === [] ? null : $evaluation->latency($durations);
            $turnLatency = $turnDurations === [] ? null : $evaluation->latency($turnDurations);
            $metrics['p50_conversation_ms'] = $conversationLatency['p50_ms'] ?? null;
            $metrics['p95_conversation_ms'] = $conversationLatency['p95_ms'] ?? null;
            $metrics['p50_turn_ms'] = $turnLatency['p50_ms'] ?? null;
            $metrics['p95_turn_ms'] = $turnLatency['p95_ms'] ?? null;
            $metrics['unique_cases'] = count($caseHashes);
            $metrics['repeat_consistency_rate'] = $runs > 1 ? count(array_filter($caseHashes, fn (array $hashes): bool => count(array_unique($hashes)) === 1)) / count($caseHashes) : null;
            $factHashes = array_filter($factHashes, fn (array $hashes): bool => array_any($hashes, fn (?string $hash): bool => $hash !== null));
            $metrics['presentation_fact_cases'] = count($factHashes);
            $metrics['presentation_fact_consistency_rate'] = $runs > 1 && $factHashes !== []
                ? count(array_filter($factHashes, fn (array $hashes): bool => count(array_unique($hashes)) === 1)) / count($factHashes) : null;
            $metrics['release_gate_passed'] = $catalogStable && $pipelineStable
                && $metrics['unique_cases'] >= 50 && $metrics['reviewed'] === $metrics['cases']
                && $metrics['pass_rate'] >= 0.95 && $metrics['grounding_rate'] >= 0.90
                && $metrics['privacy_failures'] === 0 && $metrics['average_language_score'] >= 4;
            $metrics['accuracy_gate_passed'] = $metrics['release_gate_passed'] && $metrics['intent_macro_f1'] !== null
                && $metrics['intent_macro_f1'] >= 0.95 && $metrics['state_accuracy'] >= 0.98
                && $metrics['grounding_rate'] >= 0.95 && $metrics['average_completeness'] >= 4
                && $this->option('split') === 'held_out' && $this->option('catalog-version') !== 'unversioned'
                && $metrics['state_labeled_turns'] >= 50 && count($languageIntentLabels[$language] ?? []) >= 50
                && $metrics['fluent_reviewed'] === $metrics['cases'];
        }
        unset($metrics);
        $generatedTurns = array_sum(array_column($summary, 'generated_turns'));
        $expectedGeneratedTurns = array_sum(array_column($summary, 'expected_generated_turns'));
        $matchedGeneratedTurns = array_sum(array_column($summary, 'matched_generated_turns'));
        $providerRequirementMet = ! $this->option('require-generated')
            || ($expectedGeneratedTurns > 0 ? $matchedGeneratedTurns === $expectedGeneratedTurns : $generatedTurns > 0);
        $report = [
            'generated_turns' => $generatedTurns,
            'expected_generated_turns' => $expectedGeneratedTurns,
            'matched_generated_turns' => $matchedGeneratedTurns,
            'expected_generation_coverage' => $expectedGeneratedTurns > 0 ? $matchedGeneratedTurns / $expectedGeneratedTurns : null,
            'require_generated' => (bool) $this->option('require-generated'),
            'provider_requirement_met' => $providerRequirementMet,
            'pipeline_version' => $pipelineVersion,
            'pipeline_stable_before_after' => $pipelineStable,
            'catalog_version' => $this->option('catalog-version'),
            'catalog_fingerprint' => $catalogFingerprint,
            'catalog_stable_before_after' => $catalogStable,
            'latency_by_run' => $evaluation->latencyByRun($results),
            'split' => $this->option('split'),
            'intent_macro_f1' => $evaluation->macroF1($intentLabels),
            'model_intent_macro_f1' => $evaluation->macroF1($modelIntentLabels),
            'model_understanding_coverage' => $intentLabels !== [] ? count($modelIntentLabels) / count($intentLabels) : null,
            'live_pause_ms' => $this->option('live') ? $pause : 0,
            'state_labeled_turns' => count($stateChecks),
            'state_accuracy' => $stateChecks !== [] ? count(array_filter($stateChecks)) / count($stateChecks) : null,
            'mode' => $this->option('live') ? 'live' : 'offline',
            'runs' => $runs,
            'dataset_hash' => $datasetHash,
            'dialogue_hint_model' => $dialogueReplay['model_version'] ?? null,
            'configured_model' => $evaluatedConfiguration['gemini']['model'],
            'staging_comparison' => $stagingComparison,
            'reply_prompt_template_revision' => $liveReplyPrompt ? $evaluatedConfiguration['reply_prompt']['template_revision'] : null,
            'reply_prompt_languages' => array_values(array_intersect(['en', 'tl', 'ceb', 'hil'], $evaluatedConfiguration['reply_prompt']['languages'])),
            'language_hint_mode' => $liveHint ? $hintMode : ($hintReplay === [] ? 'off' : 'replay'),
            'language_hint_model' => $liveHint ? $evaluatedConfiguration['language_hint']['model_version'] : ($hintReplay['model_version'] ?? null),
            'language_hint_languages' => app(ChatbotLanguageHint::class)->allowedLanguages(),
            'language_hint_fingerprint' => $hintReplay === [] ? null : hash('sha256', json_encode($hintReplay, JSON_THROW_ON_ERROR)),
            'planned_text_call_ceiling' => $this->option('live') ? $plannedCalls : 0,
            'provider_response_usage' => $providerUsage,
            'output_limit_hits' => array_sum(array_map(fn (array $result): int => array_sum(array_map(
                fn (array $turn): int => count(array_filter($turn['provider_responses'], fn (array $response): bool => $response['limit_reached'])), $result['turns'],
            )), $results)),
            'output_limit_note' => 'A token limit hit is a truncation indicator, not proof that content was omitted.',
            'configuration' => [
                'enabled' => $evaluatedConfiguration['enabled'], 'model_led' => $evaluatedConfiguration['model_led'],
                'full_catalog_pipeline' => $evaluatedConfiguration['full_catalog_pipeline'], 'multipart' => $evaluatedConfiguration['multipart'],
                'dialogue_repair' => $evaluatedConfiguration['dialogue_repair'],
                'adaptive' => $evaluatedConfiguration['adaptive'], 'advice_enabled' => $evaluatedConfiguration['advice_enabled'],
                'typed_claims' => $evaluatedConfiguration['typed_claims'], 'localization_enabled' => $evaluatedConfiguration['localization_enabled'],
                'gemini' => Arr::only($evaluatedConfiguration['gemini'], [
                    'validation_enabled', 'max_calls', 'max_concurrent_turns', 'deadline_seconds',
                    'scope_timeout_seconds', 'response_timeout_seconds', 'validation_timeout_seconds',
                    'enforce_project_limits', 'requests_per_minute', 'requests_per_day', 'tokens_per_minute',
                    'max_output_tokens',
                ]),
            ],
            'cost' => null,
            'cost_note' => 'Response token usage is grouped by actual role and model. Apply verified per-model rates to input tokens and billable output tokens, including thinking where applicable. Failed attempts, embedding, retrieval and hosting charges require separate billing evidence.',
            'presentation_fact_note' => 'Fact hashes cover delivered product cards and structured fact rows, including section order. Prose claims require separate human review.',
            'automated_checks' => ['response language metadata', 'labeled routing, attributes and clarification', 'case-specific required and forbidden text', 'turn-specific part text coverage (not semantic correctness)', 'labeled turn entity references, clarification and ordered section content'],
            'human_review_required' => true, 'summary' => $summary, 'results' => $results,
        ];
        if ($this->option('prepare-reviews') && $pipelineStable && $catalogStable) {
            $packet = [];
            foreach ($results as $result) {
                $packet[$result['id'].':'.$result['run']] = [
                    'answer_hash' => $result['answer_hash'], 'questions' => $result['questions'],
                    'answers' => array_column($result['turns'], 'message'), 'reviewed_language' => $result['language'],
                    'expected_turn_languages' => array_map(fn (array $turn): ?string => $turn['expected_language'] ?? null, $result['turns']),
                    'diagnostic_reasons' => array_map(fn (array $turn): array => [
                        'draft' => $turn['draft_reason'], 'typed_claim' => $turn['typed_claim_failure'], 'review' => $turn['review_reason'],
                    ], $result['turns']),
                    'reviewer_id' => null, 'fluent_speaker' => null, 'grounded' => null, 'privacy_pass' => null, 'claims_supported' => null,
                    'citations_correct' => null, 'claim_citations_present' => null,
                    'language_score' => null, 'directness' => null, 'completeness' => null, 'naturalness' => null, 'unnecessary_question' => null,
                ];
            }
            $path = 'chatbot-evaluations/review-'.hash('sha256', json_encode($packet, JSON_THROW_ON_ERROR)).'.json';
            if (! Storage::disk('local')->put($path, json_encode($packet, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR))) {
                $this->error('Unable to write the private review packet.');

                return self::FAILURE;
            }
            $report['review_packet'] = Storage::disk('local')->path($path);
        }
        $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return $allPassed && $providerRequirementMet && $pipelineStable && $catalogStable ? self::SUCCESS : self::FAILURE;
    }

    private function pipelineFingerprint(): ?string
    {
        $pipelineFiles = [__FILE__, config_path('ai_integration.php'), resource_path('data/chatbot-wording-contract.json'),
            resource_path('data/chatbot-reviewed-wording.json'), app_path('Repositories/Catalog/CatalogSearchIntent.php'),
            app_path('Repositories/Catalog/ProductCatalogRepository.php')];
        foreach (['Services/Chatbot/*.php', 'Services/Chatbot/Retrieval/*.php', 'Ai/Agents/Chatbot*.php',
            'Actions/Chatbot/*.php', 'Actions/Chatbot/Context/*.php'] as $pattern) {
            $matches = glob(app_path($pattern));
            if ($matches === false) {
                return null;
            }
            array_push($pipelineFiles, ...$matches);
        }
        sort($pipelineFiles, SORT_STRING);
        $digest = hash_init('sha256');
        foreach ($pipelineFiles as $path) {
            $fileHash = is_readable($path) ? hash_file('sha256', $path) : false;
            if ($fileHash === false) {
                return null;
            }
            hash_update($digest, $fileHash);
        }

        return hash_final($digest);
    }

    /** Fingerprint catalog, branch and knowledge inputs without retaining source rows. */
    private function catalogFingerprint(): string
    {
        $digest = hash_init('sha256');
        Product::query()->customerEligible()->select(['id', 'category_id', 'name', 'product_code', 'brand', 'description', 'price', 'discount_price'])
            ->with(['category:id,name,is_active', 'inventory:product_id,quantity,reorder_level', 'componentProfile:id,product_id,current_revision,review_status,updated_at'])
            ->chunkById(100, function (Collection $products) use ($digest): void {
                foreach ($products as $product) {
                    hash_update($digest, json_encode([
                        'product' => $product->only(['id', 'category_id', 'name', 'product_code', 'brand', 'description', 'price', 'discount_price']),
                        'category' => $product->category->only(['id', 'name', 'is_active']),
                        'inventory' => $product->inventory?->only(['quantity', 'reorder_level']),
                        'specification_revision' => $product->componentProfile?->only(['current_revision', 'review_status', 'updated_at']),
                    ], JSON_THROW_ON_ERROR));
                }
            });
        hash_update($digest, json_encode(['operational_branch_city' => config('battlefront.operational_branch_city')], JSON_THROW_ON_ERROR));
        Branch::query()->select(['id', 'name', 'address', 'city', 'contact_number', 'email', 'operating_hours', 'latitude', 'longitude', 'is_published'])
            ->chunkById(100, function (Collection $branches) use ($digest): void {
                foreach ($branches as $branch) {
                    hash_update($digest, json_encode(['branch' => $branch->getAttributes()], JSON_THROW_ON_ERROR));
                }
            });
        ChatbotKnowledge::query()->active()->select(['id', 'category', 'question_pattern', 'response_template', 'priority', 'translations'])
            ->chunkById(100, function (Collection $entries) use ($digest): void {
                foreach ($entries as $entry) {
                    hash_update($digest, json_encode(['knowledge' => $entry->getAttributes()], JSON_THROW_ON_ERROR));
                }
            });

        return hash_final($digest);
    }

    /** @return array<mixed>|null */
    private function readJson(string $path): ?array
    {
        try {
            if (! is_file($path) || filesize($path) > 2_000_000) {
                $this->error('Evaluation JSON must be an existing file smaller than 2 MB.');

                return null;
            }
            $contents = file_get_contents($path);
            if ($contents === false) {
                $this->error('Evaluation JSON could not be read.');

                return null;
            }
            $data = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) ? $data : null;
        } catch (JsonException) {
            $this->error('Evaluation JSON is invalid.');

            return null;
        }
    }
}
