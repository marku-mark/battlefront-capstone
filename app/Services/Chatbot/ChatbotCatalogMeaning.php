<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\Context\ResolveProductContext;

class ChatbotCatalogMeaning
{
    public function __construct(
        private ChatbotLanguage $language,
        private ChatbotPriceIntent $prices,
        private ChatbotBranchAvailability $availability,
        private ResolveProductContext $products,
    ) {}

    /**
     * @param  array<string, mixed>  $part
     * @return array{type: string, intent: array<string, mixed>}|null
     */
    public function pending(string $message, array $part = []): ?array
    {
        $canonical = $this->language->canonical($message, preserveCpu: true);
        $price = $this->prices->resolve($canonical, $part);
        if ($price['error'] !== null || ! preg_match('/\b(cpu|cpus|aio)\b/u', $price['query'], $subject)
            || preg_match('/\b(?:compare|compatible|case|cooler|fan|radiator|liquid|desktop|system unit|processor|all[- ]in[- ]one)\b/iu', $price['query'])) {
            return null;
        }
        $local = $this->availability->localIntent($message);
        if ($local['product_mentions'] !== [] || $this->products->namedProducts($message)->isNotEmpty()) {
            return null;
        }
        $query = $this->language->withoutStockTiming($local['search_query']);
        $query = preg_replace('/\b(?:also|still|show|some|any|recommend|suggest|find|looking|need|want|sell|carry|price|prices|cost|much|of|list|units)\b/iu', ' ', $query) ?? $query;
        $query = trim(preg_replace('/\s+/u', ' ', $query) ?? $query, " \t?.!");
        $use = '';
        if (preg_match('/\A(cpu|cpus|processor|aio)\s+(gaming|school|office work|editing|streaming|work)\z/iu', $query, $useCase)) {
            $query = $useCase[1];
            $use = $useCase[2];
        }
        if (! preg_match('/\A(?:cpu|cpus|processor|aio)\z/iu', $query)) {
            return null;
        }
        $intent = [
            ...$local, ...$part,
            'intent' => $local['branch'] === '' && ($part['branch'] ?? '') === '' ? 'discovery' : 'branch_availability',
            'brand' => ($part['brand'] ?? '') ?: $local['brand'],
            'branch' => ($part['branch'] ?? '') ?: $local['branch'],
            'use_case' => ($part['use_case'] ?? '') ?: $use,
            'search_query' => '', 'product_mentions' => [], 'outcome' => 'supported', 'clarification' => 'none',
            'reference' => 'new', 'operation' => 'new_search',
            'minimum_php' => $price['minimum'], 'minimum_inclusive' => $price['minimum_inclusive'],
            'maximum_php' => $price['maximum'], 'maximum_inclusive' => $price['maximum_inclusive'],
            'sort' => match ($price['sort']) {
                'asc' => 'price_asc', 'desc' => 'price_desc', default => 'relevance',
            },
        ];

        return ['type' => $subject[1] === 'aio' ? 'aio' : 'cpu', 'intent' => $intent];
    }

    /** @return array<string, mixed>|null */
    public function explicitProcessor(string $message): ?array
    {
        $canonical = $this->language->canonical($message, preserveCpu: true);
        if (! preg_match('/\b(?:processors?|processor chips?|cpu chips?|central processing units?)\b/iu', $canonical)
            || preg_match('/\b(?:compare|compatible|versus|vs|recommend|suggest)\b/iu', $canonical)) {
            return null;
        }
        $local = $this->availability->localIntent($message);
        $query = $this->language->withoutStockTiming($local['search_query']);
        $query = trim(preg_replace('/\b(?:also|still|show|some|any|prices?|cost|much|of|list)\b/iu', ' ', $query) ?? $query);
        if ($local['product_mentions'] !== [] || ! preg_match('/\A(?:processors?(?: chips?)?|central processing units?)\z/iu', $query)) {
            return null;
        }

        return [...$local, 'category_key' => 'processor', 'search_query' => 'processor',
            'intent' => $local['branch'] === '' ? 'discovery' : 'branch_availability',
            'operation' => 'new_search', 'reference' => 'new', 'product_role' => 'main', 'constraint_updates' => []];
    }

    /** @return array<string, mixed>|null */
    public function explicitDevice(string $message): ?array
    {
        $canonical = $this->language->canonical($message);
        if (! preg_match('/\b(?:system units?|mini[ -]pc|all[- ]in[- ]one|aio cooler|liquid (?:cpu )?cooler|surveillance (?:hard drive|hdd)|(?:graphics|memory|sd) cards?|wi[ -]?fi (?:adapter|dongle))\b/iu', $canonical)
            || preg_match('/\b(?:compare|compatible|versus|vs)\b/iu', $canonical)) {
            return null;
        }
        $canonical = preg_replace('/\ball[- ]in[- ]one\b/iu', 'allinone', $canonical) ?? $canonical;
        $local = $this->availability->localIntent($canonical);
        $query = $this->language->withoutStockTiming($local['search_query']);
        $query = trim(preg_replace('/\b(?:show|any|some|want|need|price|of)\b/iu', ' ', $query) ?? $query);
        $type = match (true) {
            preg_match('/\A(?:(?:desktop )?system units?|mini[ -]pc|allinone (?:pc|computer))\z/iu', $query) === 1 => 'desktop',
            preg_match('/\A(?:aio cooler|liquid (?:cpu )?cooler)\z/iu', $query) === 1 => 'cooling',
            preg_match('/\A(?:surveillance (?:hard drive|hdd)|(?:memory|sd) cards?)\z/iu', $query) === 1 => 'storage',
            preg_match('/\Agraphics cards?\z/iu', $query) === 1 => 'graphics',
            preg_match('/\Awi[ -]?fi (?:adapter|dongle)\z/iu', $query) === 1 => 'other',
            default => null,
        };

        if ($type === null || $local['product_mentions'] !== []) {
            return null;
        }

        return [...$local, 'category_key' => $type, 'search_query' => $type === 'other' ? 'wifi adapter' : str_ireplace('allinone', 'all-in-one', $query),
            'intent' => $local['branch'] === '' ? 'discovery' : 'branch_availability', 'operation' => 'new_search', 'reference' => 'new'];
    }

    public function question(string $type): string
    {
        return $type === 'aio'
            ? 'By AIO, do you mean an all-in-one computer or a liquid CPU cooler?'
            : 'By CPU, do you mean the processor chip or a desktop system unit?';
    }

    /** @return list<array{label: string, question: string}> */
    public function choices(string $type, string $language): array
    {
        $labels = $type === 'aio' ? ['All-in-one computer', 'Liquid CPU cooler'] : ['Processor', 'Desktop system unit'];

        return array_map(fn (string $label): array => [
            'label' => app(ChatbotLocalizedResponse::class)->text($label, $language),
            'question' => $label,
        ], $labels);
    }

    /**
     * @param  array{type: string, intent: array<string, mixed>}  $pending
     * @return array<string, mixed>|null
     */
    public function resolve(string $message, array $pending): ?array
    {
        $answer = $this->language->normalized($message);
        $choice = match (true) {
            $pending['type'] === 'cpu' && preg_match('/^(?:(?:a|the|ang) )?(?:processor(?: chip)?|cpu chip)(?: (?:po|lang))?$/u', $answer) => ['processor', 'processor'],
            $pending['type'] === 'cpu' && preg_match('/^(?:(?:a|the|ang) )?(?:desktop(?: system unit)?|system unit)(?: (?:po|lang))?$/u', $answer) => ['desktop', 'system unit'],
            $pending['type'] === 'aio' && preg_match('/^(?:(?:a|the|ang) )?all[- ]in[- ]one (?:computer|pc)(?: (?:po|lang))?$/u', $answer) => ['desktop', 'all-in-one pc'],
            $pending['type'] === 'aio' && preg_match('/^(?:(?:a|the|ang) )?(?:liquid (?:cpu )?cooler|aio cooler)(?: (?:po|lang))?$/u', $answer) => ['cooling', 'aio cooler'],
            default => null,
        };

        return $choice === null ? null : [...$pending['intent'], 'category_key' => $choice[0], 'search_query' => $choice[1]];
    }
}
