<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\CategorizeChatbotQuery;
use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotGreetingAgent;
use App\Ai\Agents\ChatbotIntentAgent;
use App\Ai\Agents\ChatbotMultipartAnswerAgent;
use App\Ai\Agents\ChatbotMultipartUnderstandingAgent;
use App\Ai\Agents\ChatbotResponseAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Exception\NetworkException;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Exception\ResponseTimeoutException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Exceptions\InsufficientCreditsException;
use Laravel\Ai\Exceptions\ProviderConnectionException;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Responses\AgentResponse;
use Laravel\Ai\Responses\StructuredAgentResponse;
use Throwable;

class ChatbotAiAdapter
{
    /** @param array<string, mixed> $publicState
     * @return array<string, mixed>|null */
    public function understand(string $message, array $publicState, bool $requiresReviewedDraft = false): ?array
    {
        app(ChatbotFailureTrace::class)->understanding = null;
        $publicMessage = $this->publicMessage($message);
        if ($publicMessage === null) {
            return null;
        }
        $prompt = $this->preparePrompt($publicMessage, $publicState);
        $agent = config('ai_integration.multipart') ? new ChatbotMultipartUnderstandingAgent : new ChatbotUnderstandingAgent;
        $budget = app(ChatbotProviderBudget::class);
        $started = hrtime(true);
        $timeout = max(1, min(8, (int) config('ai_integration.gemini.scope_timeout_seconds', 6), $budget->remainingSeconds()));
        $providerMs = null;
        try {
            $response = $this->promptWithFallback($agent, $prompt, 'scope', $timeout, $requiresReviewedDraft ? 2 : 0);
            if ($response === null) {
                app(ChatbotFailureTrace::class)->record('budget_exhausted', 'scope');

                return null;
            }
            $providerMs = (int) ((hrtime(true) - $started) / 1_000_000);
            if (! $response instanceof StructuredAgentResponse) {
                return $this->rejectUnderstanding($budget, $started, $timeout, 'unstructured_response', $providerMs);
            }
            $data = $response->structured;
            $parts = [];
            $overflow = false;
            if (config('ai_integration.multipart')) {
                $parts = array_key_exists('parts', $data) ? $data['parts'] : [];
                $overflow = array_key_exists('parts_overflow', $data) ? $data['parts_overflow'] : false;
                unset($data['parts'], $data['parts_overflow']);
                if (! is_array($parts) || ! array_is_list($parts) || count($parts) > 3 || ! is_bool($overflow)) {
                    return $this->rejectUnderstanding($budget, $started, $timeout, 'invalid_multipart', $providerMs);
                }
            }
            $defaults = ['branch' => '', 'availability' => 'any', 'sort' => 'relevance', 'minimum_php' => null, 'minimum_inclusive' => true, 'maximum_inclusive' => true, 'price_scope' => 'catalog', 'product_role' => 'main'];
            $data = [...$defaults, ...$data];
            $rules = [
                'operation' => ['sometimes', Rule::in(ChatbotIntentState::OPERATIONS)],
                'constraint_updates' => ['sometimes', 'array:'.implode(',', ChatbotIntentState::FIELDS)],
                'constraint_updates.*' => ['required', Rule::in(['set', 'clear', 'retain'])],
                'outcome' => ['required', Rule::in(['supported', 'clarify', 'unsupported'])],
                'intent' => ['required', Rule::in(ChatbotUnderstandingAgent::INTENTS)],
                'shopping_goal' => ['sometimes', Rule::in(ChatbotShoppingDecision::GOALS)],
                'shopping_host' => ['sometimes', 'string', 'max:100'],
                'missing_inputs' => ['sometimes', 'array', 'list', 'max:4'],
                'missing_inputs.*' => ['distinct', Rule::in(ChatbotShoppingDecision::INPUTS)],
                'language' => ['required', Rule::in(['en', 'tl', 'ceb', 'hil', 'und'])],
                'category_key' => ['required', Rule::in(ChatbotUnderstandingAgent::CATEGORIES)],
                'search_query' => ['present', 'string', 'max:250'],
                'product_mentions' => ['present', 'array', 'max:6'], 'product_mentions.*' => ['string', 'max:200'],
                'attributes' => ['present', 'array', 'max:4'], 'attributes.*' => [Rule::in(['price', 'stock', 'specifications', 'comparison'])],
                'sort' => ['required', Rule::in(['relevance', 'price_asc', 'price_desc'])],
                'minimum_php' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
                'minimum_inclusive' => ['required', 'boolean'], 'maximum_inclusive' => ['required', 'boolean'],
                'price_scope' => ['required', Rule::in(['catalog', 'named', 'previous'])],
                'product_role' => ['required', Rule::in(['main', 'accessory', 'any'])],
                'maximum_php' => ['present', 'nullable', 'numeric', 'min:0', 'max:9999999999'],
                'excluded_brands' => ['present', 'array', 'max:6'], 'excluded_brands.*' => ['string', 'max:80'],
                'brand' => ['present', 'string', 'max:80'], 'capacity' => ['present', 'string', 'max:40'], 'use_case' => ['present', 'string', 'max:100'],
                'branch' => ['present', 'string', 'max:100'],
                'availability' => ['required', Rule::in(['any', 'in_stock'])],
                'reference' => ['required', Rule::in(['new', 'previous'])], 'position' => ['required', 'integer', 'min:0', 'max:6'],
                'clarification' => ['required', Rule::in(['none', 'cpu_meaning', 'missing_reference', 'mixed_topics', 'missing_details'])],
            ];
            $validator = Validator::make($data, $rules);

            if (array_diff(array_keys($data), array_keys($rules)) !== []) {
                return $this->rejectUnderstanding($budget, $started, $timeout, 'unknown_field', $providerMs);
            }
            if ($validator->fails()) {
                $positionFailures = $validator->failed()['position'] ?? [];
                $reason = isset($positionFailures['Min']) || isset($positionFailures['Max']) ? 'position_out_of_range' : 'invalid_fields';

                return $this->rejectUnderstanding($budget, $started, $timeout, $reason, $providerMs);
            }

            if ($this->isPrivateInput($data['search_query'])) {
                return $this->rejectUnderstanding($budget, $started, $timeout, 'invalid_fields', $providerMs);
            }
            if (($data['shopping_host'] ?? '') !== '' && mb_stripos($message, $data['shopping_host']) === false) {
                return $this->rejectUnderstanding($budget, $started, $timeout, 'invalid_fields', $providerMs);
            }

            if ($data['branch'] !== '' && mb_stripos($message, $data['branch']) === false
                && mb_strtolower($data['branch']) !== mb_strtolower($publicState['constraints']['branch'] ?? '')) {
                return $this->rejectUnderstanding($budget, $started, $timeout, 'ungrounded_branch', $providerMs);
            }

            $validatedParts = [];
            foreach ($parts as $part) {
                if (! is_array($part)) {
                    return $this->rejectUnderstanding($budget, $started, $timeout, 'invalid_multipart', $providerMs);
                }
                $part = [...$defaults, ...$part];
                $partValidator = Validator::make($part, $rules);
                if (array_diff(array_keys($part), array_keys($rules)) !== [] || $partValidator->fails()
                    || ($part['intent'] !== 'private' && $this->isPrivateInput($part['search_query']))
                    || (($part['shopping_host'] ?? '') !== '' && mb_stripos($message, $part['shopping_host']) === false)
                    || ($part['branch'] !== '' && mb_stripos($message, $part['branch']) === false
                        && mb_strtolower($part['branch']) !== mb_strtolower($publicState['constraints']['branch'] ?? ''))) {
                    return $this->rejectUnderstanding($budget, $started, $timeout, 'invalid_part', $providerMs);
                }
                $validated = $partValidator->validated();
                if ($validated['intent'] === 'private') {
                    $validated['search_query'] = '';
                }
                $validatedParts[] = $validated;
            }

            $overflow = $overflow || count($validatedParts) > 2;
            app(ChatbotFailureTrace::class)->understanding = [
                ...array_intersect_key($validator->validated(), array_flip(['outcome', 'intent', 'operation', 'attributes', 'clarification'])),
                'parts' => array_map(fn (array $part): array => array_intersect_key($part, array_flip(['outcome', 'intent', 'operation', 'attributes', 'clarification'])), $validatedParts),
            ];
            $this->recordStage($budget, 'scope', $started, $providerMs);

            return [...$validator->validated(), ...($validatedParts !== [] || $overflow ? ['parts' => $validatedParts, 'parts_overflow' => $overflow] : [])];
        } catch (Throwable $exception) {
            $details = $this->failureDetails($exception);
            $this->recordStage($budget, 'scope', $started, $providerMs ?? (int) ((hrtime(true) - $started) / 1_000_000), $details['failure']);
            app(ChatbotFailureTrace::class)->record($details['failure'], 'scope');
            $budget->recordFailure();
            $this->logAttempt($started, $timeout, $details['failure'], $details['status'], $exception::class);

            return null;
        }
    }

    private function rejectUnderstanding(ChatbotProviderBudget $budget, int $started, int $timeout, string $reason, ?int $providerMs): null
    {
        $this->recordStage($budget, 'scope', $started, $providerMs, $reason);
        app(ChatbotFailureTrace::class)->record('understanding_invalid_output', 'scope');
        $this->logAttempt($started, $timeout, 'understanding_invalid_output');

        return null;
    }

    private function recordStage(ChatbotProviderBudget $budget, string $stage, int $started, ?int $providerMs, ?string $reason = null): void
    {
        $durationMs = (int) ((hrtime(true) - $started) / 1_000_000);
        $status = $reason === null ? 'completed' : 'failed';
        $budget->recordStage($stage, $status, $durationMs);
        Log::info('Chatbot stage finished.', [
            'stage' => $stage,
            'status' => $status,
            'duration_ms' => $durationMs,
            'provider_wait_ms' => $providerMs,
            'php_ms' => $providerMs === null ? null : max(0, $durationMs - $providerMs),
            'reason' => $reason,
        ]);
    }

    public function beginTurn(): void
    {
        app(ChatbotProviderBudget::class)->reset();
    }

    /**
     * @param  'general'|'time_of_day'|'check_in'  $type
     * @param  'day'|'morning'|'afternoon'|'evening'|null  $period
     */
    public function greetingInvitation(string $language, string $type, ?string $period, bool $firstTurn): ?string
    {
        if (! $this->providerEnabled() || ! config('ai_integration.model_led') || ! config('ai_integration.greeting_ai')
            || ! in_array($language, ['en', 'tl', 'ceb', 'hil'], true)) {
            return null;
        }

        $budget = app(ChatbotProviderBudget::class);
        $context = ['language' => $language, 'type' => $type, 'period' => $period, 'first_turn' => $firstTurn];
        $stage = 'generation';
        $started = hrtime(true);
        try {
            $draft = $budget->remainingSeconds() >= 4
                ? $this->promptWithFallback(
                    new ChatbotGreetingAgent, json_encode($context, JSON_THROW_ON_ERROR), 'response', 2, fundReview: true, maxTurnAttempts: 2,
                )
                : null;
            $invitation = $draft instanceof StructuredAgentResponse && array_keys($draft->structured) === ['invitation']
                ? $draft->structured['invitation'] : null;
            if (! is_string($invitation) || ! preg_match('/\A\p{L}[\p{L}\p{M} ,\x{27}\x{2019}-]{0,118}\?\z/u', $invitation)) {
                $reason = $draft === null ? 'budget_exhausted' : 'invalid_draft';
                $this->recordStage($budget, $stage, $started, null, $reason);
                app(ChatbotFailureTrace::class)->record($draft === null ? 'budget_exhausted' : 'validation_failed', $stage);

                return null;
            }
            $this->recordStage($budget, $stage, $started, null);

            $stage = 'validation';
            $started = hrtime(true);
            $review = $this->promptWithFallback(
                new ChatbotValidationAgent(greeting: true),
                json_encode([...$context, 'invitation' => $invitation], JSON_THROW_ON_ERROR),
                'validation',
                2,
                maxTurnAttempts: 2,
            );
            $verdict = $review instanceof StructuredAgentResponse ? $review->structured : [];
            if (count($verdict) !== 2 || ($verdict['verdict'] ?? null) !== 'approve' || ($verdict['reason'] ?? null) !== 'none') {
                $reason = $review === null ? 'budget_exhausted' : 'invalid_review';
                $this->recordStage($budget, $stage, $started, null, $reason);
                app(ChatbotFailureTrace::class)->record($review === null ? 'budget_exhausted' : 'validation_failed', $stage);

                return null;
            }

            $this->recordStage($budget, $stage, $started, null);
            $budget->recordSuccess();

            return $invitation;
        } catch (Throwable $exception) {
            $failure = $this->failureDetails($exception);
            $budget->recordFailure();
            $this->recordStage($budget, $stage, $started, null, $failure['failure']);
            app(ChatbotFailureTrace::class)->record($failure['failure'], $stage);

            return null;
        }
    }

    /** @param array<string, mixed> $context
     * @return array{successful: bool, text: ?string, failure: ?string, section_answers?: array<string, string>}
     */
    public function grounded(string $message, array $context, string $language = 'en', bool $scopeChecked = false): array
    {
        $publicMessage = $this->publicMessage($message);
        if ($publicMessage === null || array_key_exists('orders', $context)) {
            return ['successful' => false, 'text' => null, 'failure' => 'offline'];
        }
        $renderer = app(ChatbotGroundedResponse::class);
        $typed = (bool) config('ai_integration.typed_claims');
        $evidence = $renderer->conversationalEvidence($context, $typed);
        $failure = ['successful' => false, 'text' => null, 'failure' => 'validation_failed'];
        if ($evidence === []) {
            app(ChatbotFailureTrace::class)->record('no_match', 'retrieval');

            return $failure;
        }
        if (! $scopeChecked && (int) config('ai_integration.gemini.max_calls', 1) >= 3) {
            $scope = $this->classify($message, requiresReviewedDraft: (bool) (config('ai_integration.adaptive') || config('ai_integration.model_led') || config('ai_integration.full_catalog_pipeline')), extendedTurn: true);
            if ($scope === null || $scope['outcome'] !== 'supported' || $scope['category'] !== 'product') {
                if (($scope['outcome'] ?? null) === 'unsupported') {
                    app(ChatbotFailureTrace::class)->scope = 'unsupported';
                }
                app(ChatbotFailureTrace::class)->record('understanding_failed', 'scope');

                return $failure;
            }
        }
        $intent = $this->publicProductIntent($message, $context, $language);
        if (isset($context['interpreted_intent'])) {
            $intent = [...$intent, ...$context['interpreted_intent'], 'language' => $language];
        }
        $price = $context['selection_constraints']['price'] ?? [];
        $catalogIntent = $intent['intent'] ?? $intent['focus'] ?? null;
        $budgetRecommendation = $typed && $catalogIntent === 'recommendation'
            && ($context['selection_constraints']['use_case'] ?? '') === ''
            && ($intent['use_case'] ?? '') === '';
        if (($context['products'] ?? []) !== [] && (($intent['intent'] ?? null) === 'discovery' || $budgetRecommendation)
            && ($price['sort'] ?? null) === null && (isset($price['minimum']) || isset($price['maximum']))
            && array_diff($intent['requested_attributes'], ['price', 'stock']) === []) {
            $intent['presentation'] = 'catalog_cards';
        }
        if ($typed) {
            $intent = $this->minimizeTypedIntent($intent);
            $facts = ['typed_facts' => $renderer->typedFacts($context)];
        } else {
            $facts = [];
        }
        $message = ! $typed && (config('ai_integration.model_led') || config('ai_integration.full_catalog_pipeline'))
            ? $publicMessage
            : app(PublicChatbotQuery::class)->minimize($message);
        $message = $message !== '' ? $message : 'product information';
        $promptContext = ['evidence' => $evidence, 'intent' => $intent, ...$facts];
        $openingOnly = $typed && ! isset($context['parts']) && ($intent['presentation'] ?? null) === 'catalog_cards';
        $prompt = $this->preparePrompt($message, $openingOnly ? array_diff_key($promptContext, ['typed_facts' => true]) : $promptContext);
        $budget = app(ChatbotProviderBudget::class);
        $started = hrtime(true);
        $reviewRequired = $typed || config('ai_integration.adaptive') || config('ai_integration.model_led') || config('ai_integration.full_catalog_pipeline') || config('ai_integration.gemini.validation_enabled');
        $reviewAllowance = $reviewRequired ? (config('ai_integration.full_catalog_pipeline') ? 5 : (int) config('ai_integration.gemini.validation_timeout_seconds', 5)) : 0;
        $replyInstructions = $scopeChecked && $reviewRequired && $reviewAllowance > 0
            && ! isset($context['parts']) && ! isset($context['clarification'])
            && ($context['products'] ?? []) !== [] && $budget->remainingSeconds() > $reviewAllowance + 1
            ? app(ChatbotReplyPrompt::class)->instructions($intent, $language, $budget)
            : null;
        $responseTimeout = max(1, min(60, (config('ai_integration.full_catalog_pipeline') ? 8 : (int) config('ai_integration.gemini.response_timeout_seconds', 9)), $budget->remainingSeconds() - $reviewAllowance));
        $currentStage = 'generation';
        $stageStarted = hrtime(true);
        $providerStarted = null;
        $providerMs = null;
        try {
            $examples = config('ai_integration.localization_enabled', true) ? app(ChatbotReviewedWording::class)->examples($language) : [];
            $agent = isset($context['parts']) ? new ChatbotMultipartAnswerAgent([], $examples)
                : new ChatbotEvidenceAgent(array_keys($evidence), $examples, openingOnly: $openingOnly, replyInstructions: $replyInstructions);
            $providerStarted = hrtime(true);
            $response = $this->promptWithFallback($agent, $prompt, 'response', $responseTimeout, fundReview: $reviewAllowance > 0);
            $providerMs = (int) ((hrtime(true) - $providerStarted) / 1_000_000);
            if ($response === null) {
                $this->recordStage($budget, 'generation', $stageStarted, $providerMs, 'budget_exhausted');
                app(ChatbotFailureTrace::class)->record('budget_exhausted', 'generation');

                return ['successful' => false, 'text' => null, 'failure' => 'budget_exhausted'];
            }
            $draft = $response instanceof StructuredAgentResponse ? $response->structured : null;
            if ($openingOnly && $draft !== null) {
                $draft = count($draft) === 2 && array_key_exists('answer', $draft) && array_key_exists('evidence_ids', $draft)
                    ? [...$draft, 'claims' => []]
                    : null;
            }
            $multipart = isset($context['parts']);
            $multipartDraft = null;
            $natural = $draft !== null && (array_key_exists('answer', $draft) || $multipart);
            $claimFailure = $typed && ! $multipart
                ? ($draft === null || count($draft) !== 3 ? 'invalid_shape' : $renderer->typedClaimFailure($draft, $facts['typed_facts']))
                : null;
            if ($claimFailure !== null) {
                $trace = app(ChatbotFailureTrace::class);
                $trace->draftReason = 'invalid_typed_claims';
                $trace->typedClaimFailure = $claimFailure;
                $text = null;
            } else {
                if ($multipart && $draft !== null) {
                    $multipartDraft = $renderer->multipartDraft($context, $draft, $typed);
                }
                $text = match (true) {
                    $draft === null => null,
                    $multipart => $multipartDraft['text'] ?? null,
                    $natural => $renderer->draft($evidence, array_diff_key($draft, $typed ? ['claims' => true] : []), $intent),
                    default => $renderer->render($renderer->evidence($context), $draft),
                };
            }
            if ($text === null) {
                $this->recordStage($budget, 'generation', $stageStarted, $providerMs, 'invalid_draft');
                app(ChatbotFailureTrace::class)->record('validation_failed', 'generation');

                return $failure;
            }
            $this->recordStage($budget, 'generation', $stageStarted, $providerMs);
            if ($natural || $reviewRequired) {
                $stageStarted = hrtime(true);
                $currentStage = 'validation';
                $providerMs = null;
                $providerStarted = null;
                $review = $this->preparePrompt($message, [...$promptContext, 'answer' => $text, ...($typed ? ['draft' => $draft] : [])]);
                $providerStarted = hrtime(true);
                $verdict = $this->promptWithFallback(new ChatbotValidationAgent, $review, 'validation', min(60, (config('ai_integration.full_catalog_pipeline') ? 10 : (int) config('ai_integration.gemini.validation_timeout_seconds', 20)), $budget->remainingSeconds()));
                $providerMs = (int) ((hrtime(true) - $providerStarted) / 1_000_000);
                if ($verdict === null) {
                    $this->recordStage($budget, 'validation', $stageStarted, $providerMs, 'budget_exhausted');
                    app(ChatbotFailureTrace::class)->record('budget_exhausted', 'validation');

                    return $failure;
                }
                $reviewData = $verdict instanceof StructuredAgentResponse ? $verdict->structured : [];
                $legacyApproval = ! $typed && $reviewData === ['verdict' => 'approve'];
                $validReview = Validator::make(['review' => $reviewData], [
                    'review' => ['required', 'array:verdict,reason'],
                    'review.verdict' => ['required', Rule::in(['approve', 'reject'])],
                    'review.reason' => ['required', Rule::in(['none', ...ChatbotValidationAgent::REJECTION_REASONS])],
                ])->passes();
                if (! $legacyApproval && (! $validReview || $reviewData['verdict'] !== 'approve' || $reviewData['reason'] !== 'none')) {
                    $reason = $validReview && $reviewData['verdict'] === 'reject'
                        && in_array($reviewData['reason'], ChatbotValidationAgent::REJECTION_REASONS, true)
                        ? $reviewData['reason'] : 'invalid_review';
                    app(ChatbotFailureTrace::class)->reviewReason = $reason;
                    Log::notice('Chatbot review rejected.', ['reason' => $reason]);
                    $this->recordStage($budget, 'validation', $stageStarted, $providerMs, $reason);
                    app(ChatbotFailureTrace::class)->record('validation_failed', 'validation');

                    return $failure;
                }
                $this->recordStage($budget, 'validation', $stageStarted, $providerMs);
            }
            $this->logAttempt($started, $responseTimeout);
            $budget->recordSuccess();

            return ['successful' => true, 'text' => $text, 'failure' => null, ...($multipartDraft === null ? [] : [
                'section_answers' => $multipartDraft['section_answers'],
            ])];
        } catch (Throwable $exception) {
            $details = $this->failureDetails($exception);
            $budget->recordFailure();
            $this->logAttempt($started, $responseTimeout, $details['failure'], $details['status'], $exception::class);
            app(ChatbotFailureTrace::class)->record($details['failure'], $currentStage);
            $providerMs ??= $providerStarted === null ? null : (int) ((hrtime(true) - $providerStarted) / 1_000_000);
            $this->recordStage($budget, $currentStage, $stageStarted, $providerMs, $details['failure']);

            return ['successful' => false, 'text' => null, 'failure' => $details['failure']];
        }
    }

    /** @param array<string, mixed> $intent
     * @return array<string, mixed> */
    private function minimizeTypedIntent(array $intent): array
    {
        $publicQuery = app(PublicChatbotQuery::class);
        $minimizeTerms = fn (array $terms): array => array_values(array_filter(array_map($publicQuery->minimize(...), $terms)));
        if (isset($intent['excluded_terms'])) {
            $intent['excluded_terms'] = $minimizeTerms($intent['excluded_terms']);
        }
        if (isset($intent['resolved_constraints'])) {
            $constraints = $intent['resolved_constraints'];
            unset($constraints['search_query']);
            foreach (['brand', 'use_case'] as $field) {
                if (isset($constraints[$field])) {
                    $constraints[$field] = $publicQuery->minimize($constraints[$field]);
                }
            }
            if (isset($constraints['capacity']) && preg_match('/^\d+(?:\.\d+)?\s*(?:MB|GB|TB)$/iD', $constraints['capacity']) !== 1) {
                unset($constraints['capacity']);
            }
            if (isset($constraints['excluded_brands'])) {
                $constraints['excluded_brands'] = $minimizeTerms($constraints['excluded_brands']);
            }
            $intent['resolved_constraints'] = $constraints;
        }
        if (isset($intent['parts'])) {
            $intent['parts'] = array_map($this->minimizeTypedIntent(...), $intent['parts']);
        }

        return $intent;
    }

    /** @param array<string, mixed> $context
     * @return array<string, mixed> */
    private function publicProductIntent(string $message, array $context, string $language): array
    {
        $query = app(ChatbotLanguage::class)->canonical($message);
        $focus = match (true) {
            preg_match('/\b(?:compare|comparison|difference|versus|vs|cheaper|cheapest)\b/iu', $query) === 1 => 'comparison',
            preg_match('/\b(?:specifications|specs|details|description)\b/iu', $query) === 1 => 'details',
            preg_match('/\b(?:price|prices|cost|how much)\b/iu', $query) === 1 => 'price',
            preg_match('/\b(?:stock|available|availability)\b/iu', $query) === 1 => 'availability',
            preg_match('/\b(?:recommend|suggest|affordable|budget)\b/iu', $query) === 1 => 'recommendation',
            default => 'browse',
        };
        $maximum = null;
        if (preg_match('/\b(?:under|below|less than|budget(?: of)?)\s*(?:PHP\s*|\x{20B1}\s*)?([\d,]+(?:\.\d{1,2})?)(?![\p{L}\p{N}])/iu', $query, $budget) === 1) {
            $maximum = (float) str_replace(',', '', $budget[1]);
        }
        preg_match_all('/\b(?:not|without|exclude|except)\s+(intel|amd|nvidia|ddr4|ddr5|gaming|used)\b/iu', $query, $excluded);
        $prices = [];
        foreach (array_slice($context['products'] ?? [], 0, 6) as $product) {
            $price = $product['discount_price'] ?? $product['price'] ?? null;
            if (isset($product['id']) && is_numeric($price) && ! ($product['is_demo'] ?? false)) {
                $prices[(string) $product['id']] = (int) round((float) $price * 100);
            }
        }
        asort($prices);
        $comparison = count($prices) >= 2 ? [
            'lowest_price_product_id' => array_key_first($prices),
            'highest_price_product_id' => array_key_last($prices),
            'difference_php' => (max($prices) - min($prices)) / 100,
            'scope' => 'Only the supplied current catalog candidates; not a performance ranking.',
        ] : null;

        return [
            'focus' => $context['conversation_focus'] ?? $focus,
            'requested_attributes' => app(ChatbotLanguage::class)->interpret($message)['attributes'],
            'language' => in_array($language, ChatbotLanguage::LANGUAGES, true) ? $language : 'en',
            'maximum_php' => $maximum,
            'excluded_terms' => array_values(array_unique(array_map('strtolower', $excluded[1]))),
            'product_ids' => array_slice(array_column($context['products'] ?? [], 'id'), 0, 6),
            'price_comparison' => $comparison,
        ];
    }

    private function roleProvider(string $role): string
    {
        $name = 'chatbot_'.$role;
        config()->set('ai.providers.'.$name, [
            'driver' => 'gemini',
            'key' => config('ai_integration.gemini.'.$role.'_key') ?: config('ai.providers.gemini.key'),
        ]);

        return $name;
    }

    private function promptWithFallback(ChatbotUnderstandingAgent|ChatbotEvidenceAgent|ChatbotGreetingAgent|ChatbotIntentAgent|ChatbotValidationAgent|ChatbotResponseAgent $agent, string $prompt, string $role, int $timeout, int $downstreamCalls = 0, bool $fundReview = false, ?int $maxTurnAttempts = null): ?AgentResponse
    {
        $primary = (string) config('ai_integration.gemini.model');
        $models = [$primary];
        $allowFallback = $maxTurnAttempts === null && config('ai_integration.gemini.fallback_enabled');
        if ($allowFallback) {
            foreach ((array) config('ai_integration.gemini.fallback_models', []) as $model) {
                if (in_array($model, ['gemini-3.5-flash-lite', 'gemini-3.1-flash-lite', 'gemini-2.5-flash-lite'], true)) {
                    $models[] = $model;
                }
            }
        }
        $budget = app(ChatbotProviderBudget::class);
        $input = $prompt."\n".$agent->instructions();
        $started = microtime(true);
        $attempted = false;
        $eligibleModel = false;
        $last = null;
        foreach (array_values(array_unique($models)) as $model) {
            $cooldownKey = 'chatbot:model:cooldown:'.hash('sha256', $model.'|'.(string) (config('ai_integration.gemini.'.$role.'_key') ?: config('ai.providers.gemini.key')));
            if ($allowFallback && Cache::has($cooldownKey)) {
                continue;
            }
            $eligibleModel = true;
            $remaining = min($budget->remainingSeconds(), (int) ceil($timeout - (microtime(true) - $started)));
            if ($remaining < 1) {
                break;
            }
            $reserved = match (true) {
                $attempted => $budget->reserveRetry($input, $downstreamCalls, $model),
                $fundReview => $budget->reserveGrounded($input, $model),
                default => $budget->reserve($input, $model, $maxTurnAttempts),
            };
            if (! $reserved) {
                break;
            }
            $attempted = true;
            $budget->recordRoleAttempt($role);
            try {
                $response = $agent->prompt($prompt, provider: $this->roleProvider($role), model: $model, timeout: $remaining);
                $response->meta->model ??= $model;
                $this->logUsage($role, $response);
                $attributes = (new \ReflectionClass($agent))->getAttributes(MaxTokens::class);
                $limit = $attributes !== [] ? $attributes[0]->newInstance()->value : null;
                $trace = app(ChatbotFailureTrace::class);
                if (count($trace->providerResponses) < 3) {
                    $trace->providerResponses[] = ['role' => $role, 'model' => $model,
                        'input_tokens' => (int) $response->usage->promptTokens, 'thought_tokens' => $response->usage->reasoningTokens,
                        'output_tokens' => (int) $response->usage->completionTokens, 'output_limit' => $limit,
                        'limit_reached' => $limit !== null && $response->usage->completionTokens >= $limit];
                }

                return $response;
            } catch (Throwable $exception) {
                $budget->recordFailedAttempt();
                $details = $this->failureDetails($exception);
                $switchable = in_array($details['failure'], ['rate_limited', 'provider_overloaded'], true);
                if (! $allowFallback || ! $switchable) {
                    throw $exception;
                }
                $last = $exception;
                $seconds = max(1, min(86400, (int) config('ai_integration.gemini.model_cooldown_seconds', 60)));
                for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
                    if ($cause instanceof RequestException && ctype_digit((string) $cause->response->header('Retry-After'))) {
                        $seconds = max($seconds, min(86400, (int) $cause->response->header('Retry-After')));
                    }
                }
                Cache::put($cooldownKey, true, $seconds);
                Log::notice('Chatbot model temporarily unavailable.', ['role' => $role, 'model' => $model, 'failure' => $details['failure']]);
            }
        }

        if ($last !== null || ! $eligibleModel) {
            throw $last ?? RateLimitedException::forProvider('gemini');
        }

        return null;
    }

    private function logUsage(string $role, AgentResponse $response): void
    {
        $budget = app(ChatbotProviderBudget::class);
        $budget->recordUsage((int) $response->usage->promptTokens, (int) $response->usage->completionTokens, $response->usage->reasoningTokens);
        $budget->recordRoleUsage($role, (int) $response->usage->promptTokens, (int) $response->usage->completionTokens, $response->usage->reasoningTokens);
        Log::info('Chatbot provider usage.', [
            'role' => $role,
            'model' => $response->meta->model ?? (string) config('ai_integration.gemini.model'),
            'input_tokens' => $response->usage->promptTokens,
            'output_tokens' => $response->usage->completionTokens,
            'thought_tokens' => $response->usage->reasoningTokens,
        ]);
    }

    /** @return array{outcome: string, category: string, intent: string, language: string}|null */
    public function classify(string $message, bool $requiresReviewedDraft = false, bool $extendedTurn = false): ?array
    {
        $publicMessage = $this->publicMessage($message);
        if ($publicMessage === null) {
            return null;
        }
        $agent = new ChatbotIntentAgent;
        $started = hrtime(true);
        $budget = app(ChatbotProviderBudget::class);
        $providerStarted = null;
        $providerMs = null;
        $reason = 'invalid_classification';
        try {
            $allowed = [];
            foreach (ChatbotIntentAgent::INTENTS as $intent => $definition) {
                $allowed[$definition['category']][] = $intent;
            }
            $query = app(PublicChatbotQuery::class)->minimize($publicMessage);
            if ($query === '') {
                return null;
            }
            $prompt = $this->preparePrompt($query, ['allowed_intents' => $allowed]);
            $providerStarted = hrtime(true);
            $response = $this->promptWithFallback(
                $agent,
                $prompt,
                'scope',
                min($agent->timeout(), config('ai_integration.adaptive') ? 4 : $agent->timeout(), $budget->remainingSeconds()),
                $requiresReviewedDraft ? 2 : 0,
                maxTurnAttempts: ! $extendedTurn && (int) config('ai_integration.gemini.max_calls', 1) === 1 ? 1 : null,
            );
            $providerMs = (int) ((hrtime(true) - $providerStarted) / 1_000_000);
            if ($response === null) {
                $reason = 'budget_exhausted';

                return null;
            }
            if (! $response instanceof StructuredAgentResponse) {
                $this->logAttempt($started, $agent->timeout(), 'invalid_classification');

                return null;
            }
            $data = $response->structured;
            if (! config('ai_integration.advice_enabled') && in_array($data['intent'] ?? null, ['catalog_recommendation', 'component_compatibility'], true)) {
                $reason = 'intent_disabled';

                return null;
            }
            $validator = Validator::make(['classification' => $data], [
                'classification' => ['required', 'array:outcome,category,intent,language'],
                'classification.outcome' => ['required', Rule::in(['supported', 'uncertain', 'unsupported'])],
                'classification.category' => ['required', Rule::in(['product', 'store', 'order', 'faq', 'unsupported'])],
                'classification.intent' => ['required', Rule::in([...array_keys(ChatbotIntentAgent::INTENTS), 'none'])],
                'classification.language' => ['required', Rule::in([...ChatbotLanguage::LANGUAGES, 'und'])],
            ]);
            if ($validator->fails()
                || ! is_string($data['outcome']) || ! is_string($data['category'])
                || ! is_string($data['intent']) || ! is_string($data['language'])
                || ($data['outcome'] === 'supported'
                    ? (ChatbotIntentAgent::INTENTS[$data['intent']]['category'] ?? null) !== $data['category']
                    : ($data['category'] !== 'unsupported' || $data['intent'] !== 'none'))) {
                $this->logAttempt($started, $agent->timeout(), 'invalid_classification');

                return null;
            }
            $this->logAttempt($started, $agent->timeout());
            $reason = null;

            return ['outcome' => $data['outcome'], 'category' => $data['category'], 'intent' => $data['intent'], 'language' => $data['language']];
        } catch (Throwable $exception) {
            $details = $this->failureDetails($exception);
            $reason = $details['failure'];
            $this->logAttempt($started, $agent->timeout(), $details['failure'], $details['status'], $exception::class);

            return null;
        } finally {
            if ($providerStarted !== null) {
                $this->recordStage($budget, 'scope', $started, $providerMs ?? (int) ((hrtime(true) - $providerStarted) / 1_000_000), $reason);
            }
        }
    }

    /**
     * Generate chatbot wording from application-prepared input.
     *
     * @param  array<string|int, mixed>  $context
     * @return array{successful: true, text: string, failure: null}|array{successful: false, text: null, failure: string}
     */
    public function generate(string $prompt, array $context, string $language = 'en'): array
    {
        if (! $this->providerEnabled() || $this->isPrivateInput($prompt) || array_key_exists('orders', $context)) {
            return ['successful' => false, 'text' => null, 'failure' => 'offline'];
        }
        $preparedPrompt = $this->preparePrompt($prompt, $context);
        $agent = new ChatbotResponseAgent($language);
        $budget = app(ChatbotProviderBudget::class);
        $timeout = min($agent->timeout(), $budget->remainingSeconds());
        if ($timeout === 0) {
            return ['successful' => false, 'text' => null, 'failure' => 'timeout'];
        }
        $started = hrtime(true);

        try {
            $response = $this->promptWithFallback($agent, $preparedPrompt, 'response', $timeout, maxTurnAttempts: 1);
            if ($response === null) {
                app(ChatbotFailureTrace::class)->record('budget_exhausted', 'generation');

                return ['successful' => false, 'text' => null, 'failure' => 'budget_exhausted'];
            }
            $text = trim($response->text);
        } catch (Throwable $exception) {
            $details = $this->failureDetails($exception);
            app(ChatbotFailureTrace::class)->record($details['failure'], 'generation');
            $budget->recordFailure();
            $this->logAttempt($started, $timeout, $details['failure'], $details['status'], $exception::class);

            return [
                'successful' => false,
                'text' => null,
                'failure' => $details['failure'],
            ];
        }

        if ($text === '') {
            app(ChatbotFailureTrace::class)->record('empty_response', 'generation');
            $this->logAttempt($started, $timeout, 'empty_response');

            return [
                'successful' => false,
                'text' => null,
                'failure' => 'empty_response',
            ];
        }

        $budget->recordSuccess();
        $this->logAttempt($started, $timeout);

        return [
            'successful' => true,
            'text' => $text,
            'failure' => null,
        ];
    }

    private function isPrivateInput(string $message): bool
    {
        $boundary = app(ClassifyChatbotInquiry::class);

        return $boundary->containsSensitiveInput($message) || $boundary->isPrivateSupport($message);
    }

    private function providerEnabled(): bool
    {
        return (bool) config('ai_integration.enabled') && ! config('ai_integration.offline');
    }

    private function publicMessage(string $message): ?string
    {
        if (! $this->providerEnabled()) {
            return null;
        }

        $publicText = preg_replace('/(?![\n\r\t])[\p{Cf}\p{Cc}]/u', '', $message);

        return $publicText === null || trim($publicText) === '' || $this->isPrivateInput($publicText)
            || app(CategorizeChatbotQuery::class)->isOffScopeCommand($publicText)
            ? null
            : mb_substr($publicText, 0, 1000);
    }

    /** @return array{failure: string, status: int|null} */
    private function failureDetails(Throwable $exception): array
    {
        $status = null;
        $timeout = false;
        $connection = false;

        for ($cause = $exception; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                $status = $cause->response->status();
            }
            $timeout = $timeout || $cause instanceof ConnectTimeoutException || $cause instanceof NetworkTimeoutException || $cause instanceof ResponseTimeoutException;
            $connection = $connection || $cause instanceof ProviderConnectionException || $cause instanceof ConnectionException || $cause instanceof NetworkException;
        }

        return [
            'failure' => match (true) {
                $timeout, in_array($status, [408, 504], true) => 'timeout',
                $exception instanceof RateLimitedException, $status === 429 => 'rate_limited',
                $exception instanceof InsufficientCreditsException, $status === 402 => 'quota_exhausted',
                in_array($status, [401, 403], true) => 'authentication_failed',
                $connection => 'connection_failed',
                $exception instanceof ProviderOverloadedException => 'provider_overloaded',
                default => 'provider_unavailable',
            },
            'status' => $status,
        ];
    }

    private function logAttempt(int $started, int $timeout, ?string $failure = null, ?int $status = null, ?string $exceptionClass = null): void
    {
        $context = [
            'provider' => 'gemini',
            'model' => (string) config('ai_integration.gemini.model'),
            'duration_ms' => (int) round((hrtime(true) - $started) / 1_000_000),
            'timeout_seconds' => $timeout,
            'failure' => $failure,
            'http_status' => $status,
            'exception_class' => $exceptionClass,
        ];

        if ($failure === null) {
            Log::info('Chatbot provider attempt completed.', $context);
        } else {
            Log::warning('Chatbot provider attempt failed.', $context);
        }
    }

    /**
     * @param  array<string|int, mixed>  $context
     */
    private function preparePrompt(string $prompt, array $context): string
    {
        $prompt = trim($prompt);

        if ($prompt === '') {
            throw new InvalidArgumentException('The prepared chatbot prompt must not be blank.');
        }

        $this->ensureScalarContext($context);

        try {
            $encodedPrompt = json_encode(
                $prompt,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
            $encodedContext = json_encode(
                $context,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
            );
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'The prepared chatbot input must be valid UTF-8 JSON data.',
                previous: $exception,
            );
        }

        return <<<PROMPT
            Customer message (JSON string):
            {$encodedPrompt}

            Authoritative context (JSON):
            {$encodedContext}
            PROMPT;
    }

    /**
     * @param  array<string|int, mixed>  $context
     */
    private function ensureScalarContext(array $context): void
    {
        foreach ($context as $value) {
            if (is_array($value)) {
                $this->ensureScalarContext($value);

                continue;
            }

            if (! is_scalar($value) && $value !== null) {
                throw new InvalidArgumentException(
                    'The prepared chatbot context may contain only arrays, scalar values, and null.',
                );
            }
        }
    }
}
