<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Actions\Chatbot\Context\ResolveChatbotRuleGuidance;
use App\Actions\Chatbot\Context\ResolveFaqContext;
use App\Actions\Chatbot\Context\ResolveStoreContext;
use App\Actions\Chatbot\RenderChatbotFallback;
use App\Enums\ChatbotQueryCategory;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Repositories\Catalog\CatalogSearchIntent;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class ChatbotMultipartResponse
{
    private const BROWSE_REQUEST = '(?:do you (?:(?:also|still|currently) )?(?:have|carry|stock)|(?:can|could) (?:i (?:also )?(?:have|get)|you (?:also )?(?:show me|find))|show me|is there|are there|available)(?: (?:also|any|some))*';

    private const REQUEST_PREFIX = self::BROWSE_REQUEST.'|i (?:also )?(?:need|want)|i am looking for|looking for|find|price(?: and stock)? of|stock of|details of|specifications of|maghanap ng|pangita (?:ug|and)|pangitaa ang';

    /** @return list<array<string, mixed>> */
    public function categoryList(string $message): array
    {
        if (preg_match('/[.!?]+\h+(?=["\p{L}])/u', $message)) {
            $parts = $this->catalogParts($message, splitTerseSentences: true);
            if ($parts !== []) {
                return $parts;
            }
        }

        return $this->catalogParts($message, splitTerseSentences: false);
    }

    /** @return list<array<string, mixed>> */
    private function catalogParts(string $message, bool $splitTerseSentences): array
    {
        $language = app(ChatbotLanguage::class);
        $separator = '\s*(?:,(?!\d)|;|\h+&\h+|\s/\s|\b(?:and|at|kag|ug|og|pati|tsaka)\b)\s*';
        $fragments = preg_split('/("[^"]*")/u', $message, flags: PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $query = implode(' ', array_map(fn (string $fragment): string => str_starts_with($fragment, '"')
            ? $fragment
            : $language->canonical(str_replace(["\r\n", "\r", "\n"], ';', $fragment), preserveCpu: true), $fragments));
        $query = trim($query);
        if (! preg_match('~'.$separator.'|[.!?]\s+\S~iu', $query)
            || preg_match('/^(?:compare|which is better)\b|\bcompatible with\b/iu', $query)) {
            return [];
        }
        $branchIntent = app(ChatbotBranchAvailability::class)->catalogQuery($query) !== $query
            ? app(ChatbotBranchAvailability::class)->localIntent($message) : ['branch' => ''];
        if ($branchIntent['branch'] !== '') {
            $query = app(ChatbotBranchAvailability::class)->catalogQuery($query);
        }
        $query = $language->withoutStockTiming($query);
        $advicePrefix = '(?:can you |could you )?(?:recommend|suggest|help me (?:find|choose)|find me)(?:\s+me)?\s+(?:(?:a|an|some)\s+)?';
        $prefix = '(?:(?:also|what about)\b[,:]?\s+)?(?:'.self::REQUEST_PREFIX.')\b[,:]?\s+(?:(?:a|an|the)\s+)?';
        $browse = preg_match('/^'.self::BROWSE_REQUEST.'\b/iu', $query) === 1;
        $sharedPrice = preg_match('/^price(?: and stock)? of\b/iu', $query) === 1;
        $sharedAdvice = preg_match('/^'.$advicePrefix.'/iu', trim($query)) === 1;
        $query = preg_replace('/^'.$advicePrefix.'/iu', '', trim($query)) ?? $query;
        $query = preg_replace('/^'.$prefix.'/iu', '', trim($query)) ?? $query;
        $query = preg_replace('/"[^"]*"(*SKIP)(*F)|[.!?]+\s+(?:and\s+)?(?:also[,:]?\s+)?(?='.$prefix.')/iu', '; ', $query) ?? $query;
        $query = preg_replace('/"[^"]*"(*SKIP)(*F)|\balso[,:]\s+(?=(?:'.self::REQUEST_PREFIX.')\b)/iu', 'also ', $query) ?? $query;
        $categories = Category::query()->where('is_active', true)->pluck('id', 'name');
        $categoryLabels = collect([...CatalogSearchIntent::categoryNames(), ...$categories->keys()])->unique()
            ->keyBy(fn (string $label): string => mb_strtolower($language->canonical($label)));
        $categoryNames = $categoryLabels->keys()->filter(fn (string $name): bool => preg_match('~'.$separator.'~iu', $name) === 1);
        $protectedNames = $categoryNames->isEmpty() ? '' : '|(?<![\p{L}\p{N}])(?:'.$categoryNames
            ->map(fn (string $name): string => preg_quote($name, '~'))->implode('|').')(?![\p{L}\p{N}])';
        $priceRange = '\bbetween\s+(?:PHP\s*|\x{20B1}\s*)?[\d,.]+\s*k?(?:\s+pesos?)?\s+and\s+(?:PHP\s*|\x{20B1}\s*)?\d';
        $sentenceSeparator = $splitTerseSentences ? '|[.!?]+\h+(?=["\p{L}])' : '';
        $clauses = preg_split('~(?:"[^"]*"|'.$priceRange.'|price and stock of'.$protectedNames.')(*SKIP)(*F)|'.$separator.$sentenceSeparator.'~iu', trim($query, ' ?.!')) ?: [];
        $clauses = array_values(array_filter($clauses, fn (string $clause): bool => trim($clause) !== ''));
        if (count($clauses) < 2) {
            return [];
        }
        $parts = [];
        $exactCategories = [];
        $catalogIntent = app(CatalogSearchIntent::class);
        foreach ($clauses as $index => $clause) {
            if (preg_match('/^(?:not|without|except|exclude|under|below|above|budget)\b/iu', trim($clause))) {
                return [];
            }
            $explicitBrowse = preg_match('/^(?:also\s+)?'.self::BROWSE_REQUEST.'\b/iu', $clause) === 1;
            if ($index > 0 && preg_match('/^'.$prefix.'/iu', $clause)) {
                $sharedPrice = false;
            }
            $advice = ! $explicitBrowse && ($sharedAdvice || preg_match('/^'.$advicePrefix.'/iu', $clause));
            $clause = preg_replace('/^'.$advicePrefix.'/iu', '', $clause) ?? $clause;
            $clause = trim(preg_replace('/^(?:'.$prefix.'|also\s+|what about\s+)/iu', '', trim($clause)) ?? $clause, ' ?.!');
            $catalog = $catalogIntent->resolveStandalone($clause);
            if ($catalog === null && ! $splitTerseSentences && ! preg_match('/\b(?:recommend|compare|compatible|for|order|payment|refund)\b/iu', $clause)) {
                $catalog = $catalogIntent->resolve($clause);
            }
            if ($catalog === null && preg_match('/^wi[ -]?fi$/iu', $clause) === 1) {
                $catalog = ['category' => 'Networking', 'query' => $clause];
            }
            $identity = [];
            if ($catalog === null || $catalog['query'] !== '') {
                $term = trim(app(ChatbotPriceIntent::class)->resolve($clause)['query'], " \t\n\r\0\x0B\"");
                $categoryName = $categoryLabels->get(mb_strtolower($term));
                if ($categoryName !== null) {
                    $catalog = ['category' => $categoryName, 'query' => ''];
                    $identity = ['catalog_category_id' => $categories->get($categoryName), 'catalog_label' => $categoryName];
                } elseif ($term !== '' && mb_strlen($term) <= 250 && ! preg_match('/\b(?:compare|compatible|order|payment|refund)\b/iu', $clause)) {
                    $exact = Product::query()->customerEligible()->with('category:id,name')
                        ->where(fn (Builder $products): Builder => $products->whereRaw('LOWER(name) = ?', [mb_strtolower($term)])
                            ->orWhereRaw('LOWER(product_code) = ?', [mb_strtolower($term)]))
                        ->limit(2)->get(['name', 'product_code', 'category_id']);
                    if ($exact->count() === 1) {
                        $product = $exact->first();
                        $catalog = ['category' => $product->category->name, 'query' => $term];
                        $exactCategories[] = $catalog['category'];
                        $identity = [
                            'catalog_label' => $product->name,
                            'intent' => $advice ? 'recommendation' : 'facts',
                            'product_mentions' => [strcasecmp($product->name, $term) === 0 ? $product->name : ($product->product_code ?? $term)],
                        ];
                    }
                }
                if ($catalog === null) {
                    return [];
                }
            }
            $parts[$catalog['category'].'|'.$catalog['query']] = [
                'outcome' => 'supported', 'intent' => $advice ? 'recommendation' : 'discovery', 'language' => 'en',
                'shopping_goal' => $advice ? 'recommend' : ($explicitBrowse || ($index === 0 && $browse) ? 'browse' : 'unspecified'),
                'category_key' => ChatbotProductRanking::FAMILIES[$catalog['category']] ?? 'other', 'search_query' => $clause, 'product_mentions' => [],
                'attributes' => ['price', 'stock'], 'maximum_php' => null, 'excluded_brands' => [],
                'brand' => '', 'capacity' => '', 'use_case' => '', 'reference' => 'new',
                'position' => 0, 'clarification' => 'none',
                'branch' => $branchIntent['branch'], 'availability' => $branchIntent['branch'] !== '' ? 'in_stock' : 'any',
                ...$identity,
            ];
        }

        $parts = array_values($parts);
        if ($sharedPrice && count($parts) === 2 && count($exactCategories) === 2 && $exactCategories[0] === $exactCategories[1]) {
            return [];
        }
        $headings = array_count_values(array_map($this->heading(...), $parts));
        foreach ($parts as &$part) {
            if ($headings[$this->heading($part)] > 1) {
                $part['catalog_label'] = trim($part['search_query'], '"');
            }
        }
        unset($part);

        return count($parts) >= 2 ? $parts : [];
    }

    /** @param array<string, mixed> $intent */
    public function heading(array $intent): string
    {
        if (isset($intent['catalog_label'])) {
            return Str::limit($intent['catalog_label'], 120, '');
        }
        $query = $intent['search_query'] ?? '';
        $catalog = app(CatalogSearchIntent::class)->resolve($query);
        $canonical = app(ChatbotLanguage::class)->canonical($query);
        foreach (['Wi-Fi' => '/\bwi[ -]?fi\b/iu', 'Keyboards' => '/\bkeyboards?\b/iu', 'Mouse pads' => '/\bmouse[ -]?pads?\b/iu', 'Mouse' => '/\b(?:mouse|mice)\b/iu', 'SSD' => '/\bssd\b/iu', 'HDD' => '/\bhdd\b/iu', 'Headsets' => '/\bheadsets?\b/iu'] as $label => $pattern) {
            if (preg_match($pattern, $canonical) === 1) {
                return $label;
            }
        }

        return match ($catalog['category'] ?? null) {
            'Motherboard' => 'Motherboards',
            'Monitor' => 'Monitors',
            default => $catalog['category'] ?? match ($intent['intent'] ?? '') {
                'support' => 'Support', 'store' => 'Store information',
                'compatibility' => 'Compatibility', default => 'Products',
            },
        };
    }

    /** @param list<array<string, mixed>> $parts
     * @param array<string, mixed> $state
     * @return array<string, mixed> */
    public function respond(array $parts, bool $overflow, array $state, ?User $customer, string $language): array
    {
        $overflow = $overflow || count($parts) > 2;
        $sections = [];
        $previousSections = $state['multipart_sections'] ?? [];
        $savedSections = count($parts) === 1 ? $previousSections : [];
        $groundedParts = [];
        $presentations = [];
        $sectionMeanings = [];
        $meaning = app(ChatbotCatalogMeaning::class);
        $canGenerate = ! $overflow && count($parts) >= 1;
        if ($overflow) {
            $sections[] = app(ChatbotLocalizedResponse::class)->text('I can handle up to two separate requests per message. Please send up to two products or questions first, then send the rest separately.', $language);
        } else {
            foreach ($parts as $index => $part) {
                $sectionIndex = $part['section_index'] ?? $index;
                if (($part['shopping_goal'] ?? null) === 'recommend' && $part['clarification'] === 'missing_details'
                    && in_array($part['intent'], ['discovery', 'recommendation'], true)) {
                    $part = [...$part, 'outcome' => 'supported', 'clarification' => 'none'];
                }
                $query = $part['search_query'];
                $category = ChatbotQueryCategory::Product;
                $context = [];
                $previousConstraints = [];
                $boundary = app(ClassifyChatbotInquiry::class);
                $resolved = false;
                $pendingMeaning = null;
                if ($part['intent'] === 'private' || $boundary->execute($query)['category'] === ChatbotQueryCategory::Order
                    || $boundary->containsSensitiveInput($query)) {
                    $text = 'Please ask about your order separately so I can check your account securely.';
                } elseif (($pendingMeaning = $meaning->pending($query, $part)) !== null) {
                    $text = $meaning->question($pendingMeaning['type']);
                    $context['clarification'] = $text;
                    $sectionMeanings[$index] = $sectionIndex;
                    $state['catalog_meanings'][$sectionIndex] = $pendingMeaning;
                } elseif ($part['outcome'] !== 'supported' || $part['clarification'] !== 'none') {
                    $text = 'Please clarify this part with a product name or a specific Battlefront question.';
                } elseif (app(ChatbotProviderBudget::class)->remainingSeconds() === 0) {
                    $text = 'This part could not be checked in time. Please send it again separately.';
                } else {
                    if ($part['intent'] === 'store') {
                        $category = ChatbotQueryCategory::Store;
                        $context = app(ResolveStoreContext::class)->execute($query);
                    } elseif ($part['intent'] === 'support') {
                        $category = ChatbotQueryCategory::Faq;
                        $rule = $boundary->execute($query)['rule_topic'];
                        $context = $rule !== null ? app(ResolveChatbotRuleGuidance::class)->execute($rule) : app(ResolveFaqContext::class)->execute($query, $language);
                    } elseif ($part['intent'] === 'compatibility') {
                        $answer = app(ChatbotCatalogAdvice::class)->compatibilityAnswer($query);
                        $context = $answer['context'] ?: ['clarification' => $answer['message']];
                    } elseif (preg_match('/^wi[ -]?fi[?.!]*$/iu', trim($query)) === 1) {
                        $context = ['products' => [], 'clarification' => 'Do you mean a Wi-Fi adapter, a router, or another networking product?'];
                    } else {
                        $partState = $state;
                        unset($partState['model_constraints'], $partState['references']['product']);
                        if ($part['reference'] === 'previous') {
                            $previousSection = $previousSections[$sectionIndex] ?? null;
                            $partState['model_constraints'] = $previousSection['constraints'] ?? [];
                            $partState['references']['product'] = $previousSection['product_ids'] ?? [];
                        }
                        $previousConstraints = $partState['model_constraints'] ?? [];
                        $decisionMessage = ($part['shopping_host'] ?? '') === '' ? $query : $query.' '.$part['shopping_host'];
                        $context = app(ChatbotCatalogSelection::class)->select($decisionMessage, $part, $partState);
                        if (isset($context['selection_constraints'])) {
                            $saved = app(ChatbotCompoundRequest::class)->bounded([$part])[0];
                            if (($saved['product_mentions'] ?? []) === []) {
                                $saved['search_query'] = mb_substr($context['search_query'] ?? $saved['search_query'], 0, 250);
                            }
                            $saved['reference'] = 'new';
                            $savedSections[$sectionIndex] = ['intent' => $saved, 'constraints' => $context['selection_constraints'],
                                'product_ids' => array_column($context['products'], 'id')];
                        }
                    }
                    if (isset($context['products'])) {
                        $context['products'] = array_slice($context['products'], 0, 3);
                    }
                    $text = $context['clarification'] ?? $context['shopping_message'] ?? app(RenderChatbotFallback::class)->execute($category, $query, $context)
                        ?? 'I could not find verified information for this part. Please ask it separately or contact the store.';
                    $resolved = $category === ChatbotQueryCategory::Product && ! isset($context['clarification']) && ! isset($context['shopping_message'])
                        && app(ChatbotGroundedResponse::class)->conversationalEvidence($context) !== [];
                }
                $canGenerate = $canGenerate && $resolved;
                $groundedParts[] = ['id' => ['a', 'b'][$index], 'heading' => $this->heading($part), 'context' => $context, 'intent' => [
                    ...array_intersect_key($part, array_flip(['minimum_php', 'minimum_inclusive', 'maximum_inclusive', 'sort', 'price_scope', 'brand', 'category_key', 'branch', 'availability', 'capacity', 'use_case'])),
                    'focus' => $part['intent'], 'requested_attributes' => $part['attributes'],
                    'required_product_ids' => in_array($part['intent'], ['comparison', 'compatibility'], true) ? array_column($context['products'] ?? [], 'id') : [],
                    'maximum_php' => isset($context['selection_constraints']) ? ($context['selection_constraints']['price']['maximum'] ?? null) : $part['maximum_php'],
                    'minimum_php' => $context['selection_constraints']['price']['minimum'] ?? null,
                    'resolved_constraints' => $context['selection_constraints'] ?? [],
                    'conversation' => app(ChatbotIntentState::class)->replyContext($part, $previousConstraints, $context['selection_constraints'] ?? []),
                    'excluded_terms' => $context['selection_constraints']['excluded_brands'] ?? $part['excluded_brands'], 'language' => $language,
                ]];
                $text = app(ChatbotLocalizedResponse::class)->text($text, $language, array_column($context['products'] ?? [], 'name'));
                $heading = $pendingMeaning === null ? $this->heading($part) : strtoupper($pendingMeaning['type']);
                $sections[] = $heading.":\n\n".$text;
                $presentation = app(ChatbotPresentation::class)->build([
                    'category' => $category, 'message' => $text,
                ], $context, in_array($part['intent'], ['comparison', 'recommendation', 'compatibility'], true) ? $part['intent'].' '.$query : $query, $customer, $language);
                $section = ['heading' => $heading, ...$presentation];
                if ($pendingMeaning !== null) {
                    $section['choices'] = $meaning->choices($pendingMeaning['type'], $language);
                }
                if (isset($context['selection_constraints'])) {
                    $section['_choice_state'] = [
                        'active' => $category->value,
                        'language' => $language,
                        ...array_intersect_key($state, ['language_preference' => true]),
                        'model_constraints' => $context['selection_constraints'],
                        'references' => ['product' => array_column($context['products'] ?? [], 'id')],
                    ];
                }
                $presentations[] = $section;
            }
        }
        unset($state['references']['product'], $state['model_constraints'], $state['pending_catalog'], $state['pending_clarification']);
        $state['multipart_sections'] = $overflow ? [] : $savedSections;
        $state['language'] = $language;
        $state['active'] = ChatbotQueryCategory::Product->value;
        foreach ($sectionMeanings as $index => $section) {
            $presentations[$index]['_choice_state'] = [...$state, 'catalog_meanings' => [$section => $state['catalog_meanings'][$section]]];
        }
        $result = ['category' => ChatbotQueryCategory::Product, 'message' => implode("\n\n", $sections), 'source' => 'fallback'];
        if ($canGenerate) {
            $draft = app(ChatbotAiAdapter::class)->grounded(implode('; ', array_column($parts, 'search_query')), [
                'parts' => $groundedParts,
                'interpreted_intent' => ['focus' => 'multipart', 'parts' => array_map(
                    fn (array $part): array => ['id' => $part['id'], ...$part['intent']], $groundedParts,
                )],
            ], $language, scopeChecked: true);
            if ($draft['successful'] && isset($draft['section_answers'])) {
                $result['message'] = $draft['text'];
                $result['source'] = 'gemini';
                foreach ($groundedParts as $index => $part) {
                    $presentations[$index]['intro'] = $draft['section_answers'][$part['id']];
                }
            }
        }

        $presentation = app(ChatbotPresentation::class)->build($result, [], '', $customer, $language);
        $presentation['clarification'] = $overflow;
        if ($presentations !== []) {
            $presentation['intro'] = '';
            $presentation['sections'] = $presentations;
            foreach ($presentations as $section) {
                foreach ($section['actions'] as $action) {
                    if (! in_array($action['kind'], ['product', 'catalog'], true)
                        && ! in_array($action['kind'], array_column($presentation['actions'], 'kind'), true)) {
                        $presentation['actions'][] = $action;
                    }
                }
            }
            $formatter = app(ChatbotPresentation::class);
            $presentation = $formatter->finalize($presentation, $language);
            $result['message'] = $formatter->plainText($presentation, $result['message']);
        }

        Log::info('Chatbot multipart reply completed.', [
            'sections' => count($presentations), 'source' => $result['source'],
            'products' => array_sum(array_map(fn (array $section): int => count($section['products']), $presentations)),
            'fallback_reason' => $result['source'] === 'fallback' ? (app(ChatbotFailureTrace::class)->event['reason'] ?? ($overflow ? 'clarification' : 'unresolved_section')) : null,
        ]);

        return [...$result, 'state' => $state, 'presentation' => $presentation];
    }
}
