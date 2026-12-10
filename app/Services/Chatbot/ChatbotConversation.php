<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\CategorizeChatbotQuery;
use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Actions\Chatbot\Context\ResolveChatbotRuleGuidance;
use App\Actions\Chatbot\Context\ResolveFaqContext;
use App\Actions\Chatbot\Context\ResolveOrderContext;
use App\Actions\Chatbot\Context\ResolveProductContext;
use App\Actions\Chatbot\Context\ResolveStoreContext;
use App\Actions\Chatbot\MatchChatbotKnowledge;
use App\Actions\Chatbot\RenderChatbotFallback;
use App\Actions\Chatbot\RouteChatbotQuery;
use App\Enums\ChatbotQueryCategory;
use App\Models\Branch;
use App\Models\Product;
use App\Models\User;
use App\Repositories\Catalog\CatalogSearchIntent;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class ChatbotConversation
{
    public function __construct(
        private ChatbotOrchestrationService $chatbot,
        private ChatbotConversationToken $tokens,
        private RouteChatbotQuery $router,
        private CategorizeChatbotQuery $categorizer,
        private ResolveProductContext $products,
        private RenderChatbotFallback $fallbackRenderer,
        private ChatbotLanguage $language = new ChatbotLanguage,
        private ChatbotMemory $memory = new ChatbotMemory,
    ) {}

    /** @return array{message: string, plain_message: string, source: string, context_token: string|null, language: string, presentation: array<string, mixed>, retain_in_browser: bool, context_status?: 'stale'} */
    public function respond(string $message, ?User $customer, ?string $token, string $contextScope, ?string $choiceToken = null): array
    {
        $subject = $contextScope.':'.($customer?->getKey() ?? 'guest');
        $choiceState = $choiceToken === null ? null : $this->tokens->decodeChoice($choiceToken, $message, $subject);
        if ($choiceToken !== null && $choiceState === null) {
            throw ValidationException::withMessages(['choice_token' => 'This follow-up is no longer available. Please ask your question again.']);
        }

        $trace = app(ChatbotFailureTrace::class);
        $trace->reset();
        $started = hrtime(true);
        $budget = app(ChatbotProviderBudget::class);
        $budget->beginConversation();
        try {
            [$response, $state] = app(MatchChatbotKnowledge::class)->withinTurn(
                fn (): array => $this->respondWithPresentation($message, $customer, $token, $subject, $choiceState),
            );
        } catch (Throwable $exception) {
            $trace->record('application_error', 'application');
            app(ChatbotFailureRecorder::class)->capture($message, '', $this->language->select($message), [], (int) ((hrtime(true) - $started) / 1_000_000));
            throw $exception;
        } finally {
            $budget->finishConversation(
                (int) ((hrtime(true) - $started) / 1_000_000),
                $response['source'] ?? 'failed',
                str_starts_with($contextScope, 'api:') ? 'mobile' : 'web',
            );
        }
        app(ChatbotFailureRecorder::class)->capture($message, $response['message'], $response['language'], $state['references']['product'] ?? [], (int) ((hrtime(true) - $started) / 1_000_000));

        return $response;
    }

    /** @param array<string, mixed>|null $choiceState
     * @return array{0: array{message: string, plain_message: string, source: string, context_token: string|null, language: string, presentation: array<string, mixed>, retain_in_browser: bool, context_status?: 'stale'}, 1: array<string, mixed>}
     */
    private function respondWithPresentation(string $message, ?User $customer, ?string $token, string $subject, ?array $choiceState): array
    {
        $currentState = $this->tokens->decode($token, $subject);
        $state = $choiceState ?? $currentState;
        if ($choiceState !== null && isset($currentState['language_preference'])) {
            $state['language_preference'] = $currentState['language_preference'];
        }
        if ($choiceState !== null && isset($currentState['greeting_variant'])) {
            $state['greeting_variant'] = $currentState['greeting_variant'];
        }
        $response = $this->respondToMessage($message, $customer, $state, $subject, $choiceState === null);
        $responseState = $this->tokens->decode($response['context_token'], $subject);
        if ($this->memory->enabled($subject)
            && (($currentState === [] && $this->tokens->isDurableReference($token, $subject))
                || ($responseState === [] && $this->tokens->isDurableReference($response['context_token'], $subject)))) {
            $response['context_status'] = 'stale';
        }
        $boundary = app(ClassifyChatbotInquiry::class);
        $response['retain_in_browser'] = ($state['active'] ?? null) !== 'order'
            && ($responseState['active'] ?? null) !== 'order'
            && empty($state['references']['order'])
            && empty($responseState['references']['order'])
            && ! $boundary->containsSensitiveInput($message)
            && ! $boundary->isPrivateSupport($message);
        $response['language'] ??= $responseState['language'] ?? $this->language->select($message);
        $response['presentation'] ??= app(ChatbotPresentation::class)->build([
            'message' => $response['message'],
            'category' => ChatbotQueryCategory::tryFrom($responseState['active'] ?? '') ?? ChatbotQueryCategory::Unsupported,
        ], [], $message, $customer, $response['language']);
        $pending = $responseState['pending'] ?? [];
        if ($pending !== []) {
            $response['presentation']['clarification'] = true;
        }
        foreach ($pending as $topic => $question) {
            $response['presentation']['choices'][] = ['label' => str_replace(['faq:', '_'], ['', ' '], $topic), 'question' => $question];
        }
        if (isset($responseState['pending_section']) || isset($responseState['pending_compound'])) {
            $response['presentation']['clarification'] = true;
            $parts = $responseState['pending_compound']['parts'] ?? array_column($responseState['multipart_sections'] ?? [], 'intent');
            foreach (array_slice($parts, 0, 2) as $part) {
                $heading = app(ChatbotMultipartResponse::class)->heading($part);
                $response['presentation']['choices'][] = ['label' => $heading, 'question' => $heading];
            }
            if (isset($responseState['pending_compound']) || ($responseState['pending_section']['other_brand'] ?? false)) {
                $response['presentation']['choices'][] = ['label' => app(ChatbotLocalizedResponse::class)->text('Both sections', $response['language']), 'question' => 'Both'];
            }
        }
        if (isset($responseState['product_clarification']) && $response['presentation']['choices'] === []) {
            $response['presentation']['clarification'] = true;
            foreach ($this->products->clarificationChoices($responseState['references']['product'] ?? []) as $product) {
                $response['presentation']['choices'][] = ['label' => $product['name'], 'question' => $product['name']];
            }
        }
        $formatter = app(ChatbotPresentation::class);
        $response['presentation'] = $formatter->finalize($response['presentation'], $response['language']);
        if ($response['presentation']['intro'] === '' && empty($response['presentation']['sections'])) {
            $response['presentation']['intro'] = trim($response['message']);
        }
        $response['plain_message'] = $formatter->plainText($response['presentation'], $response['message']);
        if ($response['presentation']['_shopping_reply'] ?? false) {
            $response['message'] = $response['plain_message'];
            unset($response['presentation']['_shopping_reply']);
        }
        foreach ($response['presentation']['sections'] ?? [] as $index => $section) {
            $response['presentation']['sections'][$index] = $this->attachChoiceContext($section, $section['_choice_state'] ?? $responseState, $subject);
        }
        $response['presentation'] = $this->attachChoiceContext($response['presentation'], $responseState, $subject);
        if ($this->memory->enabled($subject) && $response['context_token'] !== null) {
            try {
                $this->memory->recordTurn($responseState, $subject, $message, $response['message']);
            } catch (QueryException) {
                Log::warning('Chatbot memory unavailable', ['operation' => 'history']);
            }
        }

        return [$response, $responseState];
    }

    /** @param array<string, mixed> $presentation
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function attachChoiceContext(array $presentation, array $state, string $subject): array
    {
        unset($presentation['_choice_state'], $presentation['_shopping_reply']);
        if (($presentation['choices'] ?? []) !== []) {
            $presentation['choice_context'] = $this->tokens->encodeChoice($state, array_column($presentation['choices'], 'question'), $subject);
            if ($presentation['choice_context'] !== null) {
                $presentation['choice_expires_at'] = now()->addMinutes(15)->timestamp;
            }
        }

        return $presentation;
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string|null, language?: string, presentation?: array<string, mixed>|null}
     */
    private function respondToMessage(string $message, ?User $customer, array $state, string $subject, bool $isFreeText): array
    {
        if ($this->chatbot->containsSensitiveInput($message)) {
            $language = $state['language_preference'] ?? $this->language->select($message, $state['language'] ?? null);
            $result = $this->chatbot->respond($message, $customer, language: $language);

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => null, 'language' => $language];
        }

        $isNewConversation = $state === [];
        $explicitLanguage = $this->language->explicit($message);
        if ($explicitLanguage !== null) {
            $state['language_preference'] = $explicitLanguage;
        }
        $currentLanguage = $this->language->detect($message);
        $wording = app(ChatbotReplyWording::class);
        $socialMessage = $this->language->withoutLanguageRequest($message);
        $greetingLanguage = $wording->greetingLanguage($socialMessage, $currentLanguage ?? $state['language'] ?? null);
        $overviewLanguage = $wording->supportOverviewLanguage($socialMessage);
        $socialLanguage = $state['language_preference']
            ?? $overviewLanguage ?? $greetingLanguage
            ?? $currentLanguage ?? $state['language'] ?? match (true) {
                preg_match('/\b(?:salamat po|maraming salamat)\b/iu', $message) === 1 => 'tl',
                preg_match('/\b(?:salamat gid|maayong aga)\b/iu', $message) === 1 => 'hil',
                preg_match('/\b(?:daghang salamat|salamat kaayo)\b/iu', $message) === 1 => 'ceb',
                default => 'en',
            };
        $greetingVariant = $isNewConversation ? 0 : ($state['greeting_variant'] ?? 1);
        $greeting = $wording->greeting($socialMessage, $socialLanguage, $greetingVariant);
        $social = match (true) {
            $overviewLanguage !== null => $wording->supportOverview($socialLanguage),
            $greeting !== null => $greeting['opening'].' '.$greeting['invitation'],
            default => $wording->thanks($socialMessage, $socialLanguage),
        };
        if ($social !== null) {
            $state['language'] = $socialLanguage;
            if ($greetingLanguage !== null) {
                $state['greeting_variant'] = $greetingVariant % ChatbotReplyWording::FOLLOW_UP_GREETING_COUNT + 1;
            }
            $reply = $this->fallback($social, $state, $subject);
            if ($greeting !== null && $isFreeText && ($state['active'] ?? null) !== 'order'
                && empty($state['references']['order']) && ! app(ClassifyChatbotInquiry::class)->isPrivateSupport($message)) {
                $invitation = app(ChatbotAiAdapter::class)->greetingInvitation(
                    $socialLanguage, $greeting['type'], $greeting['period'], $isNewConversation,
                );
                if ($invitation !== null) {
                    $social = $greeting['opening'].' '.$invitation;
                    $reply['message'] = $social;
                    $reply['source'] = 'gemini';
                }
            }
            $actions = [];
            if ($overviewLanguage !== null || ($isNewConversation && $greetingLanguage !== null)) {
                $presentation = app(ChatbotPresentation::class);
                foreach (['catalog', 'builder', 'branches'] as $destination) {
                    $actions[] = ['kind' => $destination, 'label' => $presentation->label($destination, $socialLanguage)];
                }
            }
            $reply['presentation'] = ['intro' => $social, 'actions' => $actions, 'choices' => [], 'facts' => [], 'clarification' => false];

            return $reply;
        }
        $message = $wording->withoutGreeting($message);
        if (! $this->categorizer->isOffScopeCommand($message) && ! app(ClassifyChatbotInquiry::class)->isPrivateSupport($message)) {
            $meaningReply = $this->respondToCatalogMeaning($message, $customer, $state, $subject, $socialLanguage);
            if ($meaningReply !== null) {
                return $meaningReply;
            }
        }
        unset($state['catalog_meanings']);
        $repeatPattern = '/^(?:please )?(?:explain (?:that|it)(?: more)? simply|say (?:that|it) again|rephrase(?: that)?|simplify(?: that)?)[.!?]*$/iu';
        $explicitFollowUp = false;
        if (config('ai_integration.dialogue_repair')) {
            $originalQuery = $this->language->withoutLanguageRequest($message);
            $selectedLanguage = $state['language_preference'] ?? $currentLanguage ?? $state['language'] ?? 'en';
            $eligible = $isFreeText && ! app(ClassifyChatbotInquiry::class)->isPrivateSupport($originalQuery)
                && ! $this->categorizer->isOffScopeCommand($originalQuery);
            $topic = $eligible ? $this->publicResumeTopic($originalQuery) : null;
            $repeat = $eligible && $this->isPublicRepeat($originalQuery);
            $explicitFollowUp = $topic !== null || $repeat;
            $hint = $eligible && ! $explicitFollowUp && preg_match($repeatPattern, $originalQuery) !== 1
                ? app(ChatbotDialogueHint::class)->suggest($originalQuery, $state, $selectedLanguage) : null;
            $operation = $hint['operation'] ?? null;
            $topic ??= $operation === 'resume_topic' ? $hint['topic'] : null;
            $resume = $topic === null ? null : $this->resumePublicTopic($topic, $state);
            if ($resume !== null) {
                $state = $resume;
            }
            $active = $state['active'] ?? null;
            if ($explicitFollowUp || $resume !== null) {
                $state['language'] = $selectedLanguage;
                if ($explicitFollowUp && (! in_array($active, ['product', 'store', 'faq'], true) || ($topic !== null && $topic !== $active))) {
                    return $this->missingPublicFollowUp($topic, $state, $subject);
                }
                if (($reply = $this->repeatShoppingQuestion($state, $subject)) !== null) {
                    return $reply;
                }
                $message = 'Say it again';
            } elseif ($operation === 'repeat_active' && $this->rephraseQuestion($state) !== null) {
                $state['language'] = $selectedLanguage;
                $message = 'Say it again';
            } else {
                $state = $this->rememberInterruptedTopic($message, $state);
            }
            if ($operation === 'clarify_product' || ($active === 'product' && ($explicitFollowUp
                || ($resume !== null && count($state['references']['product'] ?? []) > 1)))) {
                $choices = $this->products->clarificationChoices($state['references']['product'] ?? []);
                if (count($choices) > 1) {
                    $state['language'] = $selectedLanguage;
                    $state['references']['product'] = array_column($choices, 'id');
                    $state['product_clarification'] = $state['product_reply_intent'] ?? 'details';

                    return $this->fallback($this->fallbackRenderer->productClarification(array_column($choices, 'name')), $state, $subject);
                }
                if ($resume !== null || $explicitFollowUp) {
                    $state['references']['product'] = array_column($choices, 'id');
                }
            }
            if ($explicitFollowUp && $this->rephraseQuestion($state) === null) {
                return $this->missingPublicFollowUp($active, $state, $subject);
            }
            if ($explicitFollowUp && $active === 'store'
                && ! Branch::query()->published()->where('city', $state['references']['store'][0])->exists()) {
                unset($state['references']['store']);

                return $this->missingPublicFollowUp('store', $state, $subject);
            }
        }

        $rephrase = preg_match($repeatPattern, $this->language->withoutLanguageRequest($message)) === 1;
        if ($rephrase) {
            if (($reply = $this->repeatShoppingQuestion($state, $subject)) !== null) {
                return $reply;
            }
            if (($state['active'] ?? null) === 'faq') {
                $state['language'] = $state['language_preference'] ?? $currentLanguage ?? $state['language'] ?? 'en';

                return $this->repeatFaq($state, $subject, $customer);
            }
            $message = $this->rephraseQuestion($state);
            if ($message === null) {
                return $this->fallback('Please tell me which product, branch, order or support question you would like help with.', $state, $subject);
            }
        }

        $privateSupport = app(ClassifyChatbotInquiry::class)->isPrivateSupport($message);
        $offScope = $this->categorizer->isOffScopeCommand($message);
        $languageHint = null;
        $state['language'] = $state['language_preference'] ?? $currentLanguage ?? ($rephrase ? ($state['language'] ?? null) : null)
            ?? ($languageHint = $privateSupport || $offScope ? null : app(ChatbotLanguageHint::class)->suggest($message, $state))
            ?? $this->language->select($message, $state['language'] ?? null);
        app(ChatbotFailureTrace::class)->languageHint = $languageHint;
        $query = $this->language->withoutLanguageRequest($message);
        if (trim($message) !== '' && $query === '') {
            return $this->fallback($explicitLanguage !== null ? 'Language preference saved.' : 'Language preference unchanged.', $state, $subject);
        }

        if ($offScope) {
            $result = $this->chatbot->respond($message, $customer, language: $state['language']);
            $preference = $state['language_preference'] ?? null;
            $context = $preference === null ? null : $this->tokens->encode(['language' => $preference, 'language_preference' => $preference], $subject, persist: false);

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $context, 'language' => $state['language']];
        }

        if (config('ai_integration.dialogue_repair')) {
            $choices = $this->router->execute($message, resolveShoppingClauses: true)['choices'];
            if (count($choices) >= 2) {
                return $this->respondToIndependentTopics($choices, $customer, $state, $subject);
            }
        }

        $branchAvailability = app(ChatbotBranchAvailability::class);
        $shopping = $privateSupport ? null : $branchAvailability->shoppingIntent($message, $state);
        $modelLedActive = config('ai_integration.enabled') && (config('ai_integration.model_led') || config('ai_integration.full_catalog_pipeline'));
        $modelLed = app(ModelLedChatbot::class);
        $previous = $state['model_constraints'] ?? [];
        if (! $privateSupport && ($state['active'] ?? null) === 'product' && empty($state['multipart_sections'])
            && ($continuation = app(ChatbotShoppingDecision::class)->continuation($query, $previous)) !== null) {
            return $this->respondToCatalog($message, $customer, $state, $subject, $continuation, $state['language']);
        }
        if (! $privateSupport && ($intent = app(ChatbotCatalogMeaning::class)->explicitDevice($message)) !== null) {
            unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound'], $state['model_constraints']);

            return $this->respondToCatalog($message, $customer, $state, $subject, $intent, $state['language']);
        }
        if (! $privateSupport && ($state['active'] ?? null) === 'product'
            && empty($state['multipart_sections']) && empty($state['pending_catalog']) && empty($state['pending'])
            && empty($state['pending_clarification']) && empty($state['product_clarification'])
            && ($refinement = $wording->refinement($query, $previous)) !== null) {
            $intent = [
                ...$branchAvailability->localIntent($refinement['budget'], $state),
                'intent' => $previous['intent'], 'operation' => 'refine', 'reference' => 'previous',
                'category_key' => $previous['category_key'], 'search_query' => $previous['search_query'],
                'attributes' => [], 'product_mentions' => [], 'availability' => 'any',
                'use_case' => $refinement['use_case'], 'constraint_updates' => $refinement['updates'],
            ];

            return $this->respondToCatalog($message, $customer, $state, $subject, $intent, $state['language']);
        }
        if (! $privateSupport && $shopping === null && ! $modelLedActive && ! $this->language->blocked($query)
            && ($intent = $branchAvailability->shoppingDialogueIntent($query)) !== null
            && (! config('ai_integration.enabled') || app(ChatbotShoppingDecision::class)->evaluate(
                $this->language->canonical($query), $intent, app(ChatbotPriceIntent::class)->resolve($this->language->canonical($query), $intent),
                $intent['search_query'], [], false,
            )['missing'] !== [])) {
            unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound']);

            return $this->respondToCatalog($message, $customer, $state, $subject, $intent, $state['language']);
        }
        if (! $privateSupport && $shopping === null
            && ($focused = $this->language->focusedCatalogRequest($query)) !== null) {
            if ($modelLedActive && $modelLed->eligible($focused, $state)) {
                $message = $query = $focused;
            } elseif (! $modelLedActive) {
                $focusedIntent = $branchAvailability->shoppingIntent($focused, []);
                if ($focusedIntent !== null || $branchAvailability->supports($focused)) {
                    unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound']);

                    return $this->respondToCatalog($focused, $customer, $state, $subject, $focusedIntent, $state['language']);
                }
            }
        }
        if (! $privateSupport && $shopping === null && $branchAvailability->isGeneralOtherBranchStockQuestion($message)) {
            unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound'], $state['pending'],
                $state['model_constraints'], $state['pending_catalog'], $state['product_clarification'], $state['references']['store'], $state['references']['product']);
            $state['active'] = ChatbotQueryCategory::Store->value;

            return $this->fallback('Stock information in this chat covers the Sagay branch only. For availability at other branches, please contact the branch directly.', $state, $subject);
        }
        $compound = $privateSupport ? null : app(ChatbotCompoundRequest::class)->resolve($message, $state);
        if ($compound !== null && ($compound['clarification'] !== null || $compound['follow_up'] || count($compound['parts']) > 2)) {
            if ($compound['clarification'] !== null) {
                return $this->fallback($compound['clarification'], $compound['state'], $subject);
            }
            app(ChatbotProviderBudget::class)->reset();
            $result = app(ChatbotMultipartResponse::class)->respond($compound['parts'], count($compound['parts']) > 2, $compound['state'], $customer, $state['language']);

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $this->tokens->encode($result['state'], $subject), 'presentation' => $result['presentation']];
        }
        if ($compound === null && $query !== '' && ! $this->language->isAcknowledgement($message)) {
            unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound']);
        }
        $budgetRecommendation = ($shopping['intent'] ?? null) === 'recommendation'
            && app(ChatbotPriceIntent::class)->resolve($this->language->canonical($query))['has_maximum'];
        $useModelForBudget = $budgetRecommendation && $modelLed->eligible($message, $state);
        if ($compound === null && $shopping !== null && ! $useModelForBudget) {
            return $this->respondToCatalog($message, $customer, $state, $subject, $shopping);
        }
        if (preg_match('/^(?:(?:i need|i want|do you have|suggest|recommend|show me) (?:an? )?)?adapters?[.?!]*$/iu', trim($this->language->canonical($message)))) {
            unset($state['model_constraints'], $state['references']['product'], $state['pending_catalog'], $state['product_clarification']);
            $intent = [...$branchAvailability->localIntent($query), 'intent' => 'recommendation',
                'shopping_goal' => 'recommend', 'search_query' => 'adapter'];

            return $this->respondToCatalog($message, $customer, $state, $subject, $intent, $state['language']);
        }
        if ($useModelForBudget || $modelLed->eligible($message, $state)) {
            $result = $modelLed->respond($message, $state, $customer, $languageHint);

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $this->tokens->encode($result['state'], $subject), 'presentation' => $result['presentation']];
        }
        $multipart = app(ChatbotMultipartResponse::class);
        $parts = $privateSupport ? [] : ($compound['parts'] ?? $multipart->categoryList($message));
        if (count($parts) === 2) {
            app(ChatbotProviderBudget::class)->reset();
            $result = $multipart->respond($parts, false, $compound['state'] ?? $state, $customer, $state['language']);

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $this->tokens->encode($result['state'], $subject), 'presentation' => $result['presentation']];
        }
        $brandDiscovery = $privateSupport ? null : $branchAvailability->brandDiscoveryIntent($message, $state);
        if ($brandDiscovery !== null) {
            return $this->respondToCatalog($message, $customer, $state, $subject, $brandDiscovery);
        }
        if (! $privateSupport && $branchAvailability->supports($message, $state)) {
            return $this->respondToCatalog($message, $customer, $state, $subject);
        }
        if (($state['model_constraints']['intent'] ?? null) === 'branch_availability'
            && (app(CatalogSearchIntent::class)->resolve($this->language->canonical($message)) !== null || $this->products->namesProduct($message))) {
            unset($state['model_constraints'], $state['pending_catalog']);
        }
        $message = Str::squish($message);
        $canonical = $this->language->canonical($message);
        $constraintFollowUp = false;
        $interpreted = $this->language->interpret($message);
        $removesBudget = preg_match('/\b(?:no budget(?: limit)?|any price|remove (?:the )?budget)\b/iu', $canonical) === 1;
        $restoresBrand = preg_match('/\b(intel|amd|nvidia)\s+(?:is\s+)?(?:okay|ok|fine|allowed)\s+(?:now|again)?\b/iu', $canonical, $restoredBrand) === 1;
        if (($state['active'] ?? null) === 'product' && config('ai_integration.advice_enabled')
            && ($interpreted['maximum_php'] !== null || $interpreted['excluded_brands'] !== [] || $removesBudget || $restoresBrand)
            && (preg_match('/^(?:(?:my|the|actually|make it|what about|and|i meant)\s+)*(?:budget|under|below|not|without|exclude|except)\b/iu', $canonical) === 1 || $removesBudget || $restoresBrand)) {
            $previous = Product::query()->customerEligible()->with('category')
                ->whereIn('id', array_slice($state['references']['product'] ?? [], 0, 6))->get();
            $categoryName = $previous->isNotEmpty() && $previous->pluck('category_id')->unique()->count() === 1
                ? $previous->first()->category->name : ($state['catalog_constraints']['category'] ?? null);
            if (is_string($categoryName)) {
                $constraintFollowUp = true;
                if ($interpreted['maximum_php'] !== null) {
                    $state['catalog_constraints']['maximum_php'] = $interpreted['maximum_php'];
                }
                if ($removesBudget) {
                    unset($state['catalog_constraints']['maximum_php']);
                }
                if ($interpreted['excluded_brands'] !== []) {
                    $state['catalog_constraints']['excluded_brands'] = $interpreted['excluded_brands'];
                }
                if ($restoresBrand) {
                    $state['catalog_constraints']['excluded_brands'] = array_values(array_filter(
                        $state['catalog_constraints']['excluded_brands'] ?? [],
                        fn (string $brand): bool => mb_strtolower($brand) !== mb_strtolower($restoredBrand[1]),
                    ));
                }
                $message = 'recommend '.$categoryName;
                if (isset($state['catalog_constraints']['maximum_php'])) {
                    $message .= ' under PHP '.$state['catalog_constraints']['maximum_php'];
                }
                foreach ($state['catalog_constraints']['excluded_brands'] ?? [] as $brand) {
                    $message .= ', not '.$brand;
                }
                unset($state['product_clarification']);
            }
        }
        if (($state['active'] ?? null) === 'product'
            && preg_match('/\b(?:first|second|third|1st|2nd|3rd)\s+(?:one|option|product)|^(?:first|second|third|1st|2nd|3rd)[.!?]*$/iu', $canonical, $ordinal) === 1) {
            $position = preg_match('/first|1st/iu', $ordinal[0]) ? 0 : (preg_match('/second|2nd/iu', $ordinal[0]) ? 1 : 2);
            $id = $state['references']['product'][$position] ?? null;
            $selected = $id === null ? null : Product::query()->customerEligible()->whereKey($id)->first();
            if ($selected === null) {
                return $this->fallback('Which product do you mean? Please provide its name or model.', $state, $subject);
            }
            $message = preg_replace('/\b(?:first|second|third|1st|2nd|3rd)(?:\s+(?:one|option|product))?/iu', $selected->name, $canonical) ?? $canonical;
            unset($state['product_clarification']);
        }
        if (($state['active'] ?? null) === 'product'
            && preg_match('/^\d+(?:\.\d+)?\s*(?:TB|GB)\s*[?.!]*$/iu', $message) === 1) {
            $previous = Product::query()->customerEligible()->with('category')
                ->whereIn('id', array_slice($state['references']['product'] ?? [], 0, 6))->get();
            if ($previous->isNotEmpty() && $previous->pluck('category_id')->unique()->count() === 1) {
                $message = $previous->first()->category->name.' '.trim($message, '?.!');
                unset($state['product_clarification']);
            }
        }
        $advice = app(ChatbotCatalogAdvice::class)->supports($message);
        if (($state['active'] ?? null) === 'faq' && is_string($state['faq_question'] ?? null)
            && ! $this->chatbot->containsSensitiveInput($message)
            && preg_match('/\bbf[\s\W_]*\d+\b/iu', $message) !== 1) {
            $previous = $state['faq_question'];
            $followUp = match ($previous) {
                'How do I use PC Builder?' => preg_match('/\bcomponents?\b/iu', $message) === 1,
                'How do I select components in PC Builder?' => preg_match('/\b(?:change|selection|usbon|palitan|ilisan|gipili|napili|ginpili)\b/iu', $message) === 1,
                'How do saved PC builds work?' => preg_match('/(?:reserv|reserb).*stock|stock.*(?:reserv|reserb)/iu', $message) === 1,
                'How do PC Builder templates work?' => preg_match('/final.*(?:price|presyo)|(?:price|presyo).*final|saved.*budget/iu', $message) === 1,
                'Where can I view PC Builder compatibility results?' => preg_match('/\b(?:unknown|draft|warning)\b|missing.*evidence|kulang.*ebidensya/iu', $message) === 1,
                'How do I search for products?' => preg_match('/\b(?:filter|brand|category|tag|salain)\b/iu', $message) === 1,
                "How can I view a product's details?" => preg_match('/\b(?:where|asa|diin|saan)\b.*\b(?:price|presyo|details)\b/iu', $message) === 1,
                'How can I check my order status?' => preg_match('/\b(?:where|asa|diin|saan)\b.*\bhistory\b/iu', $message) === 1,
                'Do you offer real-time delivery tracking?' => preg_match('/live.*(?:courier|location)|(?:courier|location).*live/iu', $message) === 1,
                default => false,
            };
            if ($followUp) {
                $message = $previous === 'How do I use PC Builder?'
                    ? 'How do I select components in PC Builder?' : $previous;
            }
        }
        if ($advice) {
            $interpreted = $this->language->interpret($message);
            if ($interpreted['excluded_brands'] !== []) {
                $state['catalog_constraints']['excluded_brands'] = $interpreted['excluded_brands'];
            }
            if ($interpreted['maximum_php'] !== null) {
                $state['catalog_constraints']['maximum_php'] = $interpreted['maximum_php'];
            }
        }

        $sensitive = $this->chatbot->containsSensitiveInput($message);
        if ($sensitive || (! $advice && $this->categorizer->isBlocked($message))) {
            $result = $this->chatbot->respond($message, $customer, language: $state['language']);
            $preference = $state['language_preference'] ?? null;
            $preferenceToken = ! $sensitive && $preference !== null
                ? $this->tokens->encode(['language' => $preference, 'language_preference' => $preference], $subject, persist: false)
                : null;

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $preferenceToken, 'language' => $state['language']];
        }

        if (config('ai_integration.enabled') && config('ai_integration.advice_enabled')
            && ($state['active'] ?? null) === 'product'
            && preg_match('/^(?:(?:do you have|show me|can you suggest|anything|something|any|and|what about)\s+)*(?:something\s+)?(?:cheaper|less expensive|under\s+(?:PHP\s*|₱\s*)?[\d,]+(?:\.\d{1,2})?|below\s+(?:PHP\s*|₱\s*)?[\d,]+(?:\.\d{1,2})?)\s*[?.!]*$/iu', $this->language->canonical($message)) === 1) {
            $previous = Product::query()->customerEligible()->with('category')
                ->whereIn('id', array_slice($state['references']['product'] ?? [], 0, 6))->get();
            if ($previous->isNotEmpty() && $previous->pluck('category_id')->unique()->count() === 1) {
                if (preg_match('/\b(?:under|below)\s*(?:PHP\s*|₱\s*)?([\d,]+(?:\.\d{1,2})?)/iu', $this->language->canonical($message), $budget) === 1) {
                    $maximum = (float) str_replace(',', '', $budget[1]);
                } else {
                    $maximum = (float) $previous->min(fn (Product $product): float => (float) ($product->discount_price ?? $product->price)) - 0.01;
                }
                if ($maximum > 0) {
                    $message = 'recommend '.$previous->first()->category->name.' under PHP '.number_format($maximum, 2, '.', '');
                    foreach ($state['catalog_constraints']['excluded_brands'] ?? [] as $brand) {
                        if (in_array($brand, ['intel', 'amd', 'nvidia'], true)) {
                            $message .= ', not '.$brand;
                        }
                    }
                    $advice = true;
                    $constraintFollowUp = true;
                    unset($state['product_clarification']);
                }
            } else {
                return $this->fallback('Which component category should I use for that budget? Please name the component and your budget in PHP.', $state, $subject);
            }
        }

        $acknowledged = $this->language->isAcknowledgement($message);
        if ($acknowledged && ($state['pending'] ?? []) !== []) {
            return $this->fallback($this->router->clarification($state['pending']), $state, $subject);
        }

        $selected = $this->selectedTopic($message);
        if ($selected !== null && str_starts_with($selected, 'faq:') && ! isset($state['pending'][$selected]) && isset($state['pending']['faq'])) {
            $selected = 'faq';
        }
        if ($selected !== null && isset($state['pending'][$selected])) {
            $message = $state['pending'][$selected];
        }
        unset($state['pending']);

        $routing = $this->router->execute($message, resolveCatalogTerms: true);
        if (! $advice && $routing['choices'] !== []) {
            $state['pending'] = $routing['choices'];

            return $this->fallback($this->router->clarification($routing['choices']), $state, $subject);
        }

        $productId = null;
        $category = $routing['category'];
        if (isset($state['product_clarification']) && $category === ChatbotQueryCategory::Product
            && $this->products->matchesCatalogTerms($message)
            && $this->products->clarificationChoices($state['references']['product'] ?? [], $message) === []) {
            unset($state['product_clarification']);
        }
        if (! $advice && ($state['active'] ?? null) === 'product' && isset($state['product_clarification'])
            && in_array($category, [ChatbotQueryCategory::Product, ChatbotQueryCategory::Unsupported], true)
            && ! $this->categorizer->requiresLiveFacts($message)) {
            $references = $state['references']['product'] ?? [];
            $choices = $this->products->clarificationChoices($references, $acknowledged ? null : $message);
            if (! $acknowledged && count($choices) === 1) {
                $productId = $choices[0]['id'];
                $message = $state['product_clarification'].' of '.$choices[0]['name'];
                $category = ChatbotQueryCategory::Product;
            } elseif ($acknowledged || $choices !== [] || $category === ChatbotQueryCategory::Unsupported) {
                $choices = $choices !== [] ? $choices : $this->products->clarificationChoices($references);
                $state['references']['product'] = array_column($choices, 'id');
                if ($choices === []) {
                    unset($state['product_clarification']);

                    return $this->fallback('Those products are no longer available in the current catalog. Please enter another product name or model.', $state, $subject);
                }

                return $this->fallback($this->fallbackRenderer->productClarification(array_column($choices, 'name')), $state, $subject);
            }
        }

        if ($acknowledged) {
            return $this->fallback('Please tell me which product, branch, order or support question you would like help with.', $state, $subject);
        }

        $matchingMessage = $this->language->canonical($message);
        $isFollowUp = ! $advice && preg_match('/\b(?:it|its|that|this|there|earlier|previous)\b|^(?:how much|and the)\b|^(?:price|available(?: pa)?)\s*[?!.]*$/iu', $matchingMessage) === 1;

        if ($isFollowUp && $this->hasExplicitEntity($message, $category)) {
            $isFollowUp = false;
        }

        if (($state['active'] ?? null) === 'store'
            && in_array($category, [ChatbotQueryCategory::Unsupported, ChatbotQueryCategory::Store], true)
            && ! $this->categorizer->requiresLiveFacts($message)
            && preg_match('/^(?:what|how) about\b/iu', $matchingMessage) === 1) {
            $namedCity = Branch::query()->published()->pluck('city')->first(
                fn (string $city): bool => str_contains(Str::lower($message), Str::lower(Str::before($city, ' City'))),
            );
            if ($namedCity !== null) {
                $message = ($state['store_intent'] ?? 'location').' of '.$namedCity.' branch';
                $category = ChatbotQueryCategory::Store;
                $isFollowUp = false;
            }
        }

        if ($isFollowUp) {
            $target = $category === ChatbotQueryCategory::Unsupported
                ? ($state['active'] ?? null)
                : $category->value;
            if (preg_match('/\b(?:earlier|previous) (?:product|order|branch|store)\b/iu', $matchingMessage) === 1) {
                $target = preg_match('/\border\b/iu', $matchingMessage) === 1 ? 'order'
                    : (preg_match('/\bproduct\b/iu', $matchingMessage) === 1 ? 'product' : 'store');
            } elseif ($target !== ($state['active'] ?? null)) {
                return $this->fallback('Which product, branch, or order do you mean? Please include its name or order reference.', $state, $subject);
            }

            $references = $state['references'][$target ?? ''] ?? [];
            if (count($references) !== 1) {
                return $this->fallback('Which product, branch, or order do you mean? Please include its name or order reference.', $state, $subject);
            }

            if ($target === 'product') {
                $productId = $references[0];
                $message = 'Product inquiry: '.$message;
            } elseif ($target === 'store') {
                $message = rtrim($message, '.?!').' at '.$references[0].' branch';
            } elseif ($target === 'order') {
                $message = rtrim($message, '.?!').' order '.$references[0];
            }
        } elseif ($category === ChatbotQueryCategory::Order
            && preg_match('/\bbf[\s\W_]*\d+\b/iu', $message) !== 1
            && ($state['active'] ?? null) === 'order'
            && count($state['references']['order'] ?? []) === 1) {
            $message = rtrim($message, '.?!').' '.$state['references']['order'][0];
        }

        $resolved = false;
        $result = $this->chatbot->respond($message, $customer, function (ChatbotQueryCategory $category, array $context) use (&$state, &$resolved, $message): void {
            $resolved = true;
            $state['active'] = $category->value;
            if ($category === ChatbotQueryCategory::Product) {
                $state['product_reply_intent'] = $this->catalogReplyIntent($message);
                unset($state['model_constraints'], $state['pending_catalog']);
                $categories = array_values(array_unique(array_column($context['products'], 'category')));
                if (count($categories) === 1) {
                    $state['catalog_constraints']['category'] = $categories[0];
                } else {
                    unset($state['catalog_constraints']['category']);
                }
                $state = $this->rememberProductReferences($state, $context);
                unset($state['product_clarification']);
                if (count($context['products']) > 1) {
                    $text = $this->language->canonical($message);
                    $price = preg_match('/\b(?:price|prices|pricing|cost|how much)\b/iu', $text) === 1;
                    $stock = preg_match('/\b(?:stock|available|availability)\b/iu', $text) === 1;
                    if ($price || $stock) {
                        $state['product_clarification'] = $price && $stock ? 'price and stock availability' : ($price ? 'price' : 'stock availability');
                    }
                }
            } elseif ($category === ChatbotQueryCategory::Store) {
                $state['references']['store'] = array_slice(array_column($context['branches'], 'city'), 0, 5);
                $state['store_intent'] = $this->storeReplyIntent($message);
            } elseif ($category === ChatbotQueryCategory::Order) {
                $canonical = $this->language->canonical($message);
                $state['order_reply_intent'] = match (true) {
                    preg_match('/\brefund\b/iu', $canonical) === 1 => 'refund status',
                    preg_match('/\breturns?\b/iu', $canonical) === 1 => 'return status',
                    preg_match('/\b(?:cancel|cancellation)\b/iu', $canonical) === 1 => 'cancellation status',
                    preg_match('/\b(?:track|tracking|shipment|delivery)\b/iu', $canonical) === 1 => 'shipment tracking',
                    preg_match('/\b(?:payment|paid)\b/iu', $canonical) === 1 => 'payment status',
                    default => 'order status',
                };
                $state['references']['order'] = array_column($context['orders'], 'reference');
            } elseif ($category === ChatbotQueryCategory::Faq) {
                unset($state['faq_question']);
                if (count($context['knowledge'] ?? []) === 1) {
                    $state['faq_question'] = $context['knowledge'][0]['question_pattern'];
                }
            }
        }, $productId, $state['language'], componentReferences: $state['component_references'] ?? []);

        if (! $resolved) {
            if ($result['category'] === ChatbotQueryCategory::Faq) {
                unset($state['faq_question']);
            }
            $state['active'] = $result['category']->value;
            unset($state['references'][$state['active']]);
            if ($state['active'] === 'product' && ! $constraintFollowUp) {
                unset($state['catalog_constraints']['category']);
            }
        }

        if ($result['source'] === 'gemini' && $state['active'] === 'product'
            && preg_match('/\b(?:stock|available|availability)\b/iu', $this->language->canonical($message)) === 1) {
            $note = app(ChatbotLocalizedResponse::class)->text('Live inventory information covers the Sagay branch only.', $state['language']);
            $result['message'] .= ' '.$note;
            $result['presentation']['follow_up'] = trim(($result['presentation']['follow_up'] ?? '').' '.$note);
        }

        return [
            'message' => $result['message'],
            'source' => $result['source'],
            'context_token' => $this->tokens->encode($state, $subject),
            'presentation' => $result['presentation'],
        ];
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string, language?: string, presentation: array<string, mixed>}|null
     */
    private function respondToCatalogMeaning(string $message, ?User $customer, array $state, string $subject, string $language): ?array
    {
        $meaning = app(ChatbotCatalogMeaning::class);
        $multipart = app(ChatbotMultipartResponse::class);
        $state['language'] = $language;
        foreach ($state['catalog_meanings'] ?? [] as $section => $pending) {
            if (($intent = $meaning->resolve($message, $pending)) === null) {
                continue;
            }
            unset($state['catalog_meanings'][$section]);
            if ($section === 'single') {
                return $this->respondToCatalog($intent['search_query'], $customer, $state, $subject, $intent, $language);
            }
            app(ChatbotProviderBudget::class)->reset();
            $result = $multipart->respond([[...$intent, 'section_index' => $section]], false, $state, $customer, $language);

            return ['message' => $result['message'], 'source' => $result['source'], 'language' => $language,
                'context_token' => $this->tokens->encode($result['state'], $subject, persist: empty($result['state']['catalog_meanings'])),
                'presentation' => $result['presentation']];
        }
        unset($state['catalog_meanings']);
        $possiblyAmbiguous = preg_match('/\b(?:cpu|cpus|aio)\b/iu', $this->language->canonical($message, preserveCpu: true));
        if ($possiblyAmbiguous && ($pending = $meaning->pending($message)) !== null) {
            unset($state['multipart_sections'], $state['pending_section'], $state['pending_compound'],
                $state['pending_catalog'], $state['pending_clarification'], $state['pending'], $state['references']['product'], $state['model_constraints']);
            $state['active'] = 'product';
            $state['catalog_meanings'] = ['single' => $pending];
            $text = app(ChatbotLocalizedResponse::class)->text($meaning->question($pending['type']), $language);

            return ['message' => $text, 'source' => 'fallback', 'language' => $language,
                'context_token' => $this->tokens->encode($state, $subject, persist: false),
                'presentation' => ['intro' => $text, 'clarification' => true, 'products' => [], 'facts' => [], 'actions' => [],
                    'choices' => $meaning->choices($pending['type'], $language)]];
        }
        if ($possiblyAmbiguous) {
            $compound = app(ChatbotCompoundRequest::class)->resolve($message, $state);
            if ($compound !== null && count($compound['parts']) === 2
                && array_any($compound['parts'], fn (array $part): bool => $meaning->pending($part['search_query'], $part) !== null)) {
                app(ChatbotProviderBudget::class)->reset();
                $result = $multipart->respond($compound['parts'], false, $compound['state'], $customer, $language);

                return ['message' => $result['message'], 'source' => $result['source'], 'language' => $language,
                    'context_token' => $this->tokens->encode($result['state'], $subject, persist: false), 'presentation' => $result['presentation']];
            }
        }

        return null;
    }

    /** @param array<string, mixed> $state
     * @param array<string, mixed>|null $intent
     * @return array{message: string, source: 'fallback', context_token: string, presentation: array<string, mixed>} */
    private function respondToCatalog(string $message, ?User $customer, array $state, string $subject, ?array $intent = null, ?string $language = null): array
    {
        $budget = app(ChatbotProviderBudget::class);
        $budget->reset();
        $started = hrtime(true);
        app(ChatbotFailureTrace::class)->scope = 'public';
        try {
            $branchAvailability = app(ChatbotBranchAvailability::class);
            $intent ??= $branchAvailability->localIntent($message, $state);
            $context = app(ChatbotCatalogSelection::class)->select($this->language->canonical($message), $intent, $state);
            $state['active'] = 'product';
            $state['product_reply_intent'] = $this->catalogReplyIntent($message);
            if (isset($context['selection_constraints'])) {
                $state['model_constraints'] = $context['selection_constraints'];
            }
            if (in_array($context['clarification_code'] ?? null, ['unknown_branch', 'ambiguous_branch'], true)) {
                $state['pending_catalog'] = ['reason' => $context['clarification_code'], 'intent' => $intent, 'alternatives' => false, 'cheaper' => false];
            } else {
                unset($state['pending_catalog']);
            }
            if (($context['clarification_code'] ?? null) !== 'identify_alternative_anchor') {
                $state = $this->rememberProductReferences($state, $context);
            }
            unset($state['pending'], $state['product_clarification']);
            $explicitLanguage = $this->language->explicit($message);
            if ($explicitLanguage !== null) {
                $state['language_preference'] = $explicitLanguage;
            }
            $state['language'] = $state['language_preference'] ?? $language ?? $this->language->select($message, $state['language'] ?? null);
            $text = $this->fallbackRenderer->execute(ChatbotQueryCategory::Product, $message, $context) ?? 'Please provide a product name or model.';
            if (isset($context['shopping_message'])) {
                $text = $context['shopping_message'];
            }
            $result = ['category' => ChatbotQueryCategory::Product, 'source' => 'fallback',
                'message' => app(ChatbotLocalizedResponse::class)->text($text, $state['language'], array_column($context['products'], 'name'))];

            return ['message' => $result['message'], 'source' => $result['source'], 'context_token' => $this->tokens->encode($state, $subject),
                'presentation' => app(ChatbotPresentation::class)->build($result, $context, $message, $customer, $state['language'])];
        } finally {
            $budget->recordTurn((int) ((hrtime(true) - $started) / 1_000_000), 'fallback');
            $budget->releaseTurn();
        }
    }

    /** @param array<string, mixed> $state */
    private function rephraseQuestion(array $state): ?string
    {
        $topic = $state['active'] ?? '';
        $references = $state['references'][$topic] ?? [];
        if ($topic === 'faq') {
            return $state['faq_question'] ?? null;
        }
        if (count($references) !== 1) {
            return null;
        }

        return match ($topic) {
            'product' => ($state['product_reply_intent'] ?? 'details').' of it',
            'store' => ($state['store_intent'] ?? 'location').' of '.$references[0].' branch',
            'order' => ($state['order_reply_intent'] ?? 'order status').' '.$references[0],
            default => null,
        };
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string, presentation?: array<string, mixed>}
     */
    private function repeatFaq(array $state, string $subject, ?User $customer): array
    {
        $question = $state['faq_question'] ?? '';
        $context = app(ResolveFaqContext::class)->execute($question, $state['language'], exactOnly: true);
        if (count($context['knowledge']) === 1) {
            $reply = $this->fallback($context['knowledge'][0]['response_template'], $state, $subject);
            $reply['presentation'] = app(ChatbotPresentation::class)->build(
                [...$reply, 'category' => ChatbotQueryCategory::Faq], $context, $question, $customer, $state['language'],
            );

            return $reply;
        }

        unset($state['faq_question']);

        return $this->missingPublicFollowUp('faq', $state, $subject);
    }

    /** @param array<string, string> $choices
     * @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string, presentation: array<string, mixed>} */
    private function respondToIndependentTopics(array $choices, ?User $customer, array $state, string $subject): array
    {
        $sections = [];
        $messages = [];
        $language = $state['language'];
        $boundary = app(ClassifyChatbotInquiry::class);
        $branchAvailability = app(ChatbotBranchAvailability::class);
        $resumable = $state['resumable_topics'] ?? [];
        $unresolved = [];
        $shoppingSections = [];

        foreach (array_slice($choices, 0, 2, preserve_keys: true) as $topic => $question) {
            $category = ChatbotQueryCategory::from(Str::before($topic, ':'));
            $branchStock = in_array($category, [ChatbotQueryCategory::Product, ChatbotQueryCategory::Store], true)
                && $branchAvailability->supports($question);
            if ($branchStock) {
                $category = ChatbotQueryCategory::Product;
            }
            $rule = $boundary->execute($question)['rule_topic'];
            $orderReferences = [];
            if ($category === ChatbotQueryCategory::Order) {
                preg_match_all('/\bbf[\s\W_]*0*(\d+)\b/iu', $question, $matches);
                $orderReferences = array_unique($matches[1]);
            }
            $shopping = $category === ChatbotQueryCategory::Product && ! $branchStock
                ? $branchAvailability->shoppingDialogueIntent($question) : null;
            $context = match ($category) {
                ChatbotQueryCategory::Product => $branchStock
                    ? $branchAvailability->localContext($question, localOnly: true)
                    : ($shopping === null ? $this->products->execute($question, localOnly: true)
                        : app(ChatbotCatalogSelection::class)->select($question, $shopping, localOnly: true)),
                ChatbotQueryCategory::Store => app(ResolveStoreContext::class)->execute($question),
                ChatbotQueryCategory::Faq => $rule === null
                    ? app(ResolveFaqContext::class)->execute($question, $language, allowSemantic: false)
                    : app(ResolveChatbotRuleGuidance::class)->execute($rule),
                ChatbotQueryCategory::Order => ['orders' => $customer !== null && count($orderReferences) === 1
                    ? app(ResolveOrderContext::class)->execute($customer, $question)['orders'] : []],
                default => [],
            };
            $fallback = match ($category) {
                ChatbotQueryCategory::Order => $customer === null
                    ? 'Please sign in with a customer account to check order status.'
                    : (count($orderReferences) === 1 ? "I couldn't find a matching order in your account."
                        : 'Please provide one BF order reference from your order history.'),
                ChatbotQueryCategory::Product => 'I could not verify a matching product. Please include its name or model.',
                default => 'Approved information for that question is currently unavailable.',
            };
            $text = $category === ChatbotQueryCategory::Order && $context['orders'] === []
                ? null
                : $this->fallbackRenderer->execute($category, $question, $context);
            if ($text === null && ($category === ChatbotQueryCategory::Product
                || ($category === ChatbotQueryCategory::Order && $customer !== null && count($orderReferences) !== 1))) {
                $context['clarification'] = $fallback;
            }
            $missing = $text === null;
            $text ??= $fallback;
            $text = app(ChatbotLocalizedResponse::class)->text($text, $language);
            $heading = app(ChatbotLocalizedResponse::class)->text(match ($category) {
                ChatbotQueryCategory::Product => 'Product information',
                ChatbotQueryCategory::Store => 'Store information',
                ChatbotQueryCategory::Order => 'Order status',
                default => 'Support guidance',
            }, $language);
            $presenter = app(ChatbotPresentation::class);
            $section = ['heading' => $heading, ...$presenter->build(
                ['category' => $category, 'message' => $text], $context, $question, $customer, $language,
            )];
            if ($missing && $category !== ChatbotQueryCategory::Order) {
                $unresolved[$category->value] = true;
                if (($state['unresolved_topics'][$category->value] ?? false) && Branch::query()->published()->exists()
                    && ! in_array('branches', array_column($section['actions'], 'kind'), true)) {
                    $section['actions'][] = ['kind' => 'branches', 'label' => $presenter->label('branches', $language)];
                }
            }
            $sections[] = $section;
            $messages[] = $heading."\n".$text;
            if ($shopping !== null && ($context['shopping_outcome'] ?? '') === 'clarify') {
                $shoppingSections[] = ['intent' => $shopping, 'constraints' => $context['selection_constraints'], 'product_ids' => []];
            }
            $snapshot = match (true) {
                $category === ChatbotQueryCategory::Product && ($context['products'] ?? []) !== [] => [
                    'references' => ['product' => array_slice(array_column($context['products'], 'id'), 0, 6)],
                    'product_reply_intent' => $this->catalogReplyIntent($question),
                ],
                $category === ChatbotQueryCategory::Store && count($context['branches']) === 1 => [
                    'references' => ['store' => array_column($context['branches'], 'city')],
                    'store_intent' => $this->storeReplyIntent($question),
                ],
                $category === ChatbotQueryCategory::Faq && count($context['knowledge'] ?? []) === 1 => [
                    'faq_question' => $context['knowledge'][0]['question_pattern'],
                ],
                default => [],
            };
            if ($snapshot !== []) {
                unset($resumable[$category->value]);
                $resumable[$category->value] = [
                    ...$snapshot,
                    'expires_at' => now()->addMinutes(15)->timestamp,
                ];
            }
        }

        unset($state['active'], $state['pending'], $state['references'], $state['catalog_constraints'], $state['model_constraints'],
            $state['component_references'], $state['multipart_sections'], $state['pending_catalog'], $state['pending_compound'],
            $state['pending_section'], $state['pending_clarification'], $state['product_clarification']);
        if ($shoppingSections !== []) {
            $state['multipart_sections'] = $shoppingSections;
        }
        $state['resumable_topics'] = array_slice($resumable, -2, preserve_keys: true);
        if ($unresolved === []) {
            unset($state['unresolved_topics']);
        } else {
            $state['unresolved_topics'] = $unresolved;
        }
        $presentation = ['intro' => '', 'sections' => $sections];
        if (count($choices) > 2) {
            $followUp = app(ChatbotLocalizedResponse::class)->text('Please send the remaining questions separately.', $language);
            $messages[] = $followUp;
            $presentation['follow_up'] = $followUp;
        }
        $reply = $this->fallback(implode("\n\n", $messages), $state, $subject);
        $reply['presentation'] = $presentation;

        return $reply;
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed> */
    private function rememberInterruptedTopic(string $message, array $state): array
    {
        $active = $state['active'] ?? null;
        if (! in_array($active, ['product', 'store', 'faq'], true)) {
            return $state;
        }

        $next = app(ClassifyChatbotInquiry::class)->execute($message)['category']->value;

        return $next === $active || $next === 'unsupported' ? $state : $this->suspendPublicTopic($state);
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed> */
    private function suspendPublicTopic(array $state): array
    {
        $active = $state['active'] ?? null;
        $hasProductReferences = $active === 'product' && ($state['references']['product'] ?? []) !== [];
        $shopping = $state['model_constraints'] ?? [];
        $pendingScope = $active === 'product' && ! empty($shopping['shopping_pending'])
            ? app(CatalogSearchIntent::class)->knownStockScope($shopping['search_query'] ?? '') : null;
        if (! in_array($active, ['product', 'store', 'faq'], true)
            || (! $hasProductReferences && $pendingScope === null && $this->rephraseQuestion($state) === null)) {
            return $state;
        }

        $topics = $state['resumable_topics'] ?? [];
        unset($topics[$active]);
        $snapshot = [
            ...array_intersect_key($state, array_flip([
                'product_reply_intent', 'store_intent', 'faq_question', 'model_constraints', 'catalog_constraints',
            ])),
            'references' => array_intersect_key($state['references'] ?? [], [$active => true]),
            'expires_at' => now()->addMinutes(15)->timestamp,
        ];
        unset($snapshot['model_constraints']['search_query']);
        if ($pendingScope !== null) {
            $snapshot['model_constraints']['search_query'] = $pendingScope['query'] ?: $pendingScope['label'];
        }
        $topics[$active] = $snapshot;
        $state['resumable_topics'] = array_slice($topics, -2, preserve_keys: true);

        return $state;
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string, presentation: array<string, mixed>}|null
     */
    private function repeatShoppingQuestion(array $state, string $subject): ?array
    {
        $constraints = $state['model_constraints'] ?? [];
        if (($state['active'] ?? null) !== 'product' || empty($constraints['shopping_pending'])) {
            return null;
        }
        $question = app(ChatbotShoppingDecision::class)->question(
            $constraints['shopping_pending'], $constraints['category_key'], $constraints['search_query'],
        );
        $reply = $this->fallback($question, $state, $subject);
        $reply['presentation'] = app(ChatbotPresentation::class)->build(
            [...$reply, 'category' => ChatbotQueryCategory::Product],
            ['clarification' => $question, 'shopping_outcome' => 'clarify'], '', null, $state['language'] ?? 'en',
        );

        return $reply;
    }

    private function publicResumeTopic(string $message): ?string
    {
        $pattern = '/^
            (?:(?:can\ we|could\ we|let[’\x27]s)\ )?
            (?: (?:go\ )?back\ to(?:\ where\ we\ left)? | resume | return\ to | pick\ up | continue\ with
                | balik(?:\ ta|\ tayo|\ kita)?\ sa | bumalik\ sa | padayon(?:\ ta|\ kita)?\ sa | balikan(?:\ natin)? )
            \ (?:the\ |my\ |na\ |ang\ )?(?:earlier\ )?
            (product|produkto|catalog|branch|store|tindahan|faq)(?:\ question)?(?:\ na\ lang|\ please|\ palihog)?[?.!]*$/iux';
        if (! preg_match($pattern, trim($message), $match)) {
            return null;
        }

        return match (strtolower($match[1])) {
            'catalog', 'produkto' => 'product',
            'branch', 'tindahan' => 'store',
            default => strtolower($match[1]),
        };
    }

    private function isPublicRepeat(string $message): bool
    {
        return preg_match('/^
            (?: (?:could\ you\ |can\ you\ |please\ )?
                (?:go\ over\ (?:that|it)\ again|recap\ (?:that|it)(?:\ for\ me)?|(?:say|repeat)\ (?:that|it)\ once\ more)
                (?:\ please|\ palihog)?
              | ulitin(?:\ na\ lang)?(?:\ po)? | (?:usab|liwat)\ palihog | palihog\ (?:usab|liwat) )
            [?.!]*$/iux', trim($message)) === 1;
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string, presentation: array<string, mixed>}
     */
    private function missingPublicFollowUp(?string $topic, array $state, string $subject): array
    {
        $message = match ($topic) {
            'product' => 'Which product do you mean? Please provide its catalog name.',
            'store' => 'Which Battlefront branch do you mean? Please provide its city.',
            default => 'Please tell me which product, branch, order or support question you would like help with.',
        };
        $reply = $this->fallback($message, $state, $subject);
        $reply['presentation'] = ['intro' => $reply['message'], 'clarification' => true, 'actions' => [], 'choices' => [], 'facts' => []];

        return $reply;
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed>|null */
    private function resumePublicTopic(string $topic, array $state): ?array
    {
        $saved = $state['resumable_topics'][$topic] ?? null;
        if ($saved === null || ($saved['expires_at'] ?? 0) <= now()->timestamp) {
            return null;
        }

        unset($saved['expires_at'], $state['resumable_topics'][$topic]);
        if (($state['active'] ?? null) !== $topic) {
            $state = $this->suspendPublicTopic($state);
        }
        unset($state['pending'], $state['pending_catalog'], $state['model_constraints'], $state['catalog_constraints'],
            $state['pending_clarification'], $state['multipart_sections'], $state['pending_compound'], $state['pending_section'],
            $state['product_clarification'], $state['component_references']);

        return [...$state, ...$saved, 'active' => $topic];
    }

    private function catalogReplyIntent(string $message): string
    {
        $canonical = $this->language->canonical($message);

        return match (true) {
            preg_match('/\b(?:price|cost|how much)\b/iu', $canonical) === 1 => 'price',
            preg_match('/\b(?:available|availability|stock)\b/iu', $canonical) === 1 => 'availability',
            default => 'details',
        };
    }

    private function storeReplyIntent(string $message): string
    {
        $canonical = $this->language->canonical($message);

        return match (true) {
            preg_match('/\b(?:hours|open|close|time)\b/iu', $canonical) === 1 => 'opening hours',
            preg_match('/\b(?:contact|phone|email|telephone)\b/iu', $canonical) === 1 => 'contact information',
            default => 'location',
        };
    }

    /** @param array<string, mixed> $state
     * @param array<string, mixed> $context
     * @return array<string, mixed> */
    private function rememberProductReferences(array $state, array $context): array
    {
        $products = $context['products'] ?? [];
        $resolvedProducts = Product::query()->customerEligible()->with('componentProfile')
            ->when(array_column($products, 'id') !== [],
                fn ($query) => $query->whereIn('id', array_column($products, 'id')),
                fn ($query) => $query->whereIn('name', array_column($products, 'name')))
            ->limit(6)->get(['id', 'name'])
            ->sortBy(fn (Product $product): int => (int) array_search($product->name, array_column($products, 'name'), true));
        $state['references']['product'] = $resolvedProducts->pluck('id')->all();
        foreach ($resolvedProducts->groupBy(fn (Product $product): string => $product->componentProfile->component_type ?? '') as $type => $components) {
            if ($type !== '') {
                $state['component_references'][$type] = $components->pluck('id')->all();
            }
        }

        return $state;
    }

    private function selectedTopic(string $message): ?string
    {
        return match (Str::of($this->language->canonical($message))->lower()->trim()->rtrim('.?!')->toString()) {
            'product', 'products', 'price', 'pricing', 'product pricing', 'product information' => 'product',
            'order', 'my order', 'order status' => 'order',
            'store', 'branch', 'store information' => 'store',
            'payment', 'payment guidance', 'payment methods' => 'faq:payment_methods',
            'proof', 'payment proof', 'payment verification' => 'faq:payment_proof',
            'delivery fee', 'delivery guidance', 'delivery cost' => 'faq:delivery_quote',
            'return', 'returns', 'return guidance' => 'faq:returns',
            'refund', 'refunds', 'refund guidance' => 'faq:refunds',
            'cancel', 'cancellation', 'cancellation guidance' => 'faq:cancellation',
            'faq', 'delivery', 'payment or delivery guidance', 'delivery information' => 'faq',
            default => null,
        };
    }

    private function hasExplicitEntity(string $message, ChatbotQueryCategory $category): bool
    {
        if ($category === ChatbotQueryCategory::Order) {
            return preg_match('/\bbf[\s\W_]*\d+\b/iu', $message) === 1;
        }

        $normalized = Str::of($message)->lower()->replaceMatches('/[^\p{L}\p{N}\s]+/u', ' ')->squish()->toString();
        if ($category === ChatbotQueryCategory::Store) {
            return Branch::query()->pluck('city')->contains(function (string $city) use ($normalized): bool {
                $city = Str::lower(Str::before($city, ' City'));

                return str_contains(" {$normalized} ", " {$city} ");
            });
        }

        if ($category === ChatbotQueryCategory::Product) {
            return $this->products->namesProduct($message) || $this->products->hasSearchTerms($message);
        }

        return $category === ChatbotQueryCategory::Faq
            && preg_match('/\b(?:it|its|that|this|there|earlier|previous)\b/iu', $this->language->canonical($message)) !== 1;
    }

    /** @param array<string, mixed> $state
     * @return array{message: string, source: string, context_token: string}
     */
    private function fallback(string $message, array $state, string $subject): array
    {
        return ['message' => app(ChatbotLocalizedResponse::class)->text($message, $state['language'] ?? 'en'), 'source' => 'fallback', 'context_token' => $this->tokens->encode($state, $subject)];
    }
}
