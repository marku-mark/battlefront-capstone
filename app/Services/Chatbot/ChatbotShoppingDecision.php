<?php

namespace App\Services\Chatbot;

use App\Models\Product;
use App\Repositories\Catalog\CatalogSearchIntent;
use App\Services\PcBuilder\CompatibilityEngine;
use Illuminate\Support\Str;

class ChatbotShoppingDecision
{
    public const GOALS = ['unspecified', 'browse', 'recommend'];

    public const INPUTS = ['product_type', 'host', 'use_case', 'budget'];

    private const BROWSE = '/^(?:(?:can|could) you\s+|just\s+)?(?:browse|show (?:me |the )?(?:options|choices|what|all)|show me|i(?: am|\x27m) just browsing|i (?:just )?want to browse|only browsing|pakita|ipakita|tan.aw lang)\b/iu';

    private const STOCK_REQUEST = '/^(?:do you (?:have|carry|sell)|available|may ara(?: bala)?(?: kamo)?|mayroon(?: ba)?(?: kayong| kayo)?|meron(?: ba)?(?: kayong| kayo)?|(?:naa|aduna)(?: ba)?(?: moy| mo| kamo)?)\b/iu';

    private const ADVICE = '/\b(?:recommend|suggest|help me (?:choose|pick|find)|find me|should i (?:buy|get|choose)|i need|i want|looking for|naghahanap|nangita|nagapangita)\b/iu';

    /** @param array<string, mixed> $intent
     * @param  array<string, mixed>  $price
     * @param  array<string, mixed>  $previous
     * @return array{goal: string, missing: list<string>, host: string, flexible_budget: bool, verified_host: Product|null, evidence_gap: bool}
     */
    public function evaluate(string $message, array $intent, array $price, string $query, array $previous, bool $exact): array
    {
        $inherited = ($intent['reference'] ?? null) === 'previous' ? $previous : [];
        $goal = $this->goal($message, $intent, $inherited);
        $family = $intent['category_key'] ?? 'other';
        $budgetFlexible = $this->flexibleBudget($message) || (
            ! isset($price['minimum']) && ! isset($price['maximum']) && ($inherited['flexible_budget'] ?? false)
        );
        $decision = ['goal' => $goal, 'missing' => [], 'host' => '', 'flexible_budget' => $budgetFlexible, 'verified_host' => null, 'evidence_gap' => false];
        if ($goal !== 'recommend' || isset($price['sort']) || ($exact && ($intent['shopping_host'] ?? '') === '')
            || ! in_array($intent['intent'] ?? null, ['discovery', 'recommendation'], true)) {
            return $decision;
        }
        if ($query === '' || ($family === 'other' && in_array('product_type', $intent['missing_inputs'] ?? [], true)
            && app(CatalogSearchIntent::class)->resolve($query) === null)) {
            $decision['missing'] = ['product_type'];

            return $decision;
        }

        $hints = $intent['missing_inputs'] ?? [];
        $needsHost = $family === 'memory' || ($inherited['requires_host'] ?? false)
            || ($intent['shopping_host'] ?? '') !== ''
            || preg_match('/\b(?:adapter|cartridge|toner|replacement (?:battery|charger)|ink refill)\b/iu', $query)
            || (in_array('host', $hints, true) && in_array($family, ['motherboard', 'processor', 'storage', 'case', 'cooling', 'power_supply', 'graphics'], true));
        if ($needsHost) {
            $host = $intent['shopping_host'] ?? '';
            if ($host === '' || mb_stripos($message, $host) === false) {
                $host = $inherited['shopping_host'] ?? '';
            }
            $decision['host'] = $host;
            if ($host === '') {
                $decision['missing'] = ['host'];
            } else {
                $decision['verified_host'] = $this->verifiedHost($host);
                $decision['evidence_gap'] = $decision['verified_host'] === null;
            }

            return $decision;
        }

        $useKnown = ($intent['use_case'] ?? '') !== '';
        $budgetKnown = $budgetFlexible || isset($price['minimum']) || isset($price['maximum']);
        $useRequired = in_array($family, ['laptop', 'desktop', 'computer'], true)
            || (in_array('use_case', $hints, true) && ! $this->hasPreference($intent));
        if (! $useKnown && ($useRequired || (! $budgetKnown && ! $this->hasPreference($intent)))) {
            $decision['missing'][] = 'use_case';
        }
        if (! $budgetKnown && $useRequired && ! $useKnown) {
            $decision['missing'][] = 'budget';
        }

        return $decision;
    }

    /** @param array<string, mixed> $intent
     * @param  array<string, mixed>  $inherited
     */
    private function goal(string $message, array $intent, array $inherited): string
    {
        $message = trim($message);
        if (preg_match(self::BROWSE, $message) || preg_match(self::STOCK_REQUEST, $message)) {
            return 'browse';
        }
        if (preg_match(self::ADVICE, $message)) {
            return 'recommend';
        }
        if (($intent['shopping_goal'] ?? '') === 'browse') {
            return 'browse';
        }
        if (($intent['shopping_goal'] ?? '') === 'recommend' || ($inherited['shopping_goal'] ?? '') === 'recommend'
            || ($intent['intent'] ?? '') === 'recommendation') {
            return 'recommend';
        }

        return ($inherited['shopping_goal'] ?? '') === 'browse' ? 'browse' : 'unspecified';
    }

    /** @param array<string, mixed> $intent */
    private function hasPreference(array $intent): bool
    {
        return ($intent['capacity'] ?? '') !== '' || ($intent['brand'] ?? '') !== '';
    }

    public function flexibleBudget(string $message): bool
    {
        return preg_match('/\b(?:any price|no (?:fixed )?budget(?: limit)?|budget (?:is )?flexible|price (?:does not matter|is flexible)|whatever the price|walang budget limit|bisan pila)\b/iu', $message) === 1;
    }

    /** @param list<string> $missing */
    public function question(array $missing, string $family, string $query): string
    {
        return match ($missing[0] ?? null) {
            'product_type' => 'What kind of product are you looking for?',
            'host' => match (true) {
                $family === 'memory' => match ($this->ramHostType($query)) {
                    'laptop' => 'What is the exact model of your laptop?',
                    'desktop' => 'What is the exact model of your motherboard?',
                    default => 'Is the RAM for a laptop or a desktop PC (system unit)? Please share the exact laptop or motherboard model.',
                },
                preg_match('/\badapters?\b/iu', $query) === 1 => 'What are you trying to connect with the adapter? Tell me the two devices or ports.',
                default => 'What device or parts does this need to work with? Please include the model or connection details.',
            },
            default => match (true) {
                ! in_array('budget', $missing, true) => 'What will you mainly use it for?',
                $family === 'laptop' => 'Sure, I can help you find a laptop. What’s your budget, and what will you mainly use it for?',
                default => 'What’s your budget, and what will you mainly use it for?',
            },
        };
    }

    private function ramHostType(string $reply): ?string
    {
        $reply = trim(mb_strtolower($reply), " \t.!?,");
        if (! preg_match('/^(?:(?:ram )?(?:for|in) )?(?:(?:a|my|the) )?(laptop|notebook|(?:standard )?motherboard|desktop(?: pc| system unit)?|pc|system unit)(?: (?:ram|memory))?$/u', $reply, $matches)) {
            return null;
        }

        return in_array($matches[1], ['laptop', 'notebook'], true) ? 'laptop' : 'desktop';
    }

    /** @param array<string, mixed> $previous
     * @return array<string, mixed>|null
     */
    public function continuation(string $message, array $previous): ?array
    {
        $missing = $previous['shopping_pending'] ?? [];
        if ($missing === [] && ($previous['shopping_evidence_gap'] ?? false)) {
            $missing = ['host'];
        }
        if ($missing === []) {
            return null;
        }
        $language = app(ChatbotLanguage::class);
        $query = trim($language->canonical($message), " \t.!?,");
        $scope = app(CatalogSearchIntent::class)->resolveStandalone($query);
        $choosingType = $scope !== null && in_array('product_type', $missing, true);
        $ramHostType = ($previous['category_key'] ?? null) === 'memory' && in_array('host', $previous['shopping_pending'] ?? [], true)
            ? $this->ramHostType($query) : null;
        if (($scope !== null && ! $choosingType && $ramHostType === null) || preg_match(self::ADVICE, $query)) {
            return null;
        }
        if (preg_match(self::BROWSE, $query) && ! preg_match('/^(?:(?:can|could) you |just )?(?:browse|show (?:me )?(?:the |some )?(?:options|choices)|(?:i am |i\x27m )?just browsing|i (?:just )?want to browse)(?: (?:anyway|for now|without filters))?$/iu', $query)) {
            return null;
        }
        $browse = preg_match(self::BROWSE, $query) === 1;
        $refinement = app(ChatbotReplyWording::class)->refinement($message, $previous);
        $use = $refinement['use_case'] ?? '';
        $host = '';
        $budgetMessage = $refinement['budget'] ?? $query;
        $price = app(ChatbotPriceIntent::class)->resolve($budgetMessage);
        $detail = trim($price['query'], ' ,;');
        $subject = $scope === null ? null : $query;
        if ($price['has_minimum'] || $price['has_maximum']) {
            [$subject, $detail] = $this->budgetSubject($detail, $previous, in_array('product_type', $missing, true));
            if ($subject === null && $detail !== '' && ! preg_match('/^(?:(?:mostly |mainly )?for |(?:i )?(?:use it|need it) for )/iu', $detail)) {
                return null;
            }
            $scope = $subject === null ? null : app(CatalogSearchIntent::class)->resolveStandalone($subject);
            $choosingType = $scope !== null && in_array('product_type', $missing, true);
        }
        if (in_array('host', $missing, true) && preg_match('/^(?:(?:it is|it\x27s|for|my (?:laptop|printer|motherboard)|model)[: ]+)?([\p{L}\p{N}][\p{L}\p{N} ._-]{1,95})$/iu', $detail, $matches)
            && preg_match('/\d/', $matches[1]) && ! $this->flexibleBudget($query)) {
            $host = trim($matches[1]);
        }
        if ($use === '' && in_array('use_case', $missing, true)
            && preg_match('/^(?:(?:mostly |mainly )?for |(?:i )?(?:use it|need it) for )([\p{L}][\p{L}\p{N} ,.-]{1,95})$/iu', $detail, $matches)) {
            $use = trim($matches[1], ' ,');
        }
        if (! $browse && ! $choosingType && $ramHostType === null && $refinement === null && $use === '' && $host === ''
            && ! $this->flexibleBudget($query) && ! $price['has_minimum'] && ! $price['has_maximum']) {
            return null;
        }
        $updates = $refinement['updates'] ?? [];
        if ($this->flexibleBudget($query)) {
            $updates['budget'] = 'clear';
        }

        $family = $previous['category_key'];
        if ($choosingType) {
            $family = match ($scope['query']) {
                'laptop', 'laptops' => 'laptop',
                'desktop', 'desktops' => 'desktop',
                default => ChatbotProductRanking::FAMILIES[$scope['category']] ?? 'other',
            };
        }

        return [
            'intent' => $browse ? 'discovery' : 'recommendation', 'reference' => 'previous', 'operation' => 'refine',
            'shopping_goal' => $browse ? 'browse' : 'recommend', 'shopping_host' => $host,
            'category_key' => $family, 'search_query' => match (true) {
                $choosingType => $subject,
                $ramHostType !== null => $ramHostType.' ram',
                default => $previous['search_query'],
            },
            'product_mentions' => [], 'attributes' => [], 'position' => 0, 'price_scope' => 'catalog',
            'minimum_php' => $price['minimum'], 'maximum_php' => $price['maximum'],
            'minimum_inclusive' => $price['minimum_inclusive'], 'maximum_inclusive' => $price['maximum_inclusive'],
            'brand' => '', 'capacity' => '', 'use_case' => Str::limit($use, 100, ''), 'excluded_brands' => [],
            'constraint_updates' => $updates,
        ];
    }

    /** @param array<string, mixed> $previous
     * @return array{string|null, string}
     */
    private function budgetSubject(string $detail, array $previous, bool $choosingType): array
    {
        $candidate = preg_replace('/^(?:for\s+(?:the|that|my)\s+|(?:the|same|that)\s+)/iu', '', $detail) ?? $detail;
        $parts = preg_split('/\s*[,;]?\s+(?=(?:mostly |mainly )?for\s+\S)/iu', $candidate, 2) ?: [$candidate];
        $subject = trim($parts[0], ' ,;');
        $catalog = app(CatalogSearchIntent::class);
        $scope = $catalog->resolveStandalone($subject);
        $previousScope = $catalog->knownStockScope($previous['search_query'] ?? '');
        if ($scope === null || (! $choosingType && ($scope['category'] !== ($previousScope['category'] ?? null)
            || $scope['query'] !== $previousScope['query']))) {
            return [null, $detail];
        }

        return [$subject, $parts[1] ?? ''];
    }

    private function verifiedHost(string $host): ?Product
    {
        $matches = Product::query()->customerEligible()
            ->where(fn ($query) => $query->whereRaw('LOWER(name) = LOWER(?)', [$host])->orWhereRaw('LOWER(product_code) = LOWER(?)', [$host]))
            ->with('componentProfile.currentApprovedRevision')->limit(2)->get();

        return $matches->count() === 1 && $this->reviewedComponent($matches->first()) !== null ? $matches->first() : null;
    }

    /** @param list<array<string, mixed>> $facts
     * @return list<array<string, mixed>>
     */
    public function verifiedMatches(Product $host, array $facts): array
    {
        $reference = $this->reviewedComponent($host);
        if ($reference === null) {
            return [];
        }
        $products = Product::query()->customerAvailable()->whereKey(array_column($facts, 'id'))
            ->with('componentProfile.currentApprovedRevision')->get()->keyBy('id');
        $engine = app(CompatibilityEngine::class);

        return array_values(array_filter($facts, function (array $fact) use ($reference, $products, $engine): bool {
            $candidate = $this->reviewedComponent($products->get($fact['id']));
            if ($candidate === null || $candidate['component_type'] === $reference['component_type']) {
                return false;
            }
            $findings = $engine->evaluate([$reference, $candidate])['findings'];
            $pair = array_values(array_filter($findings, fn (array $finding): bool => in_array($candidate['key'], $finding['component_keys'], true)
                && in_array($reference['key'], $finding['component_keys'], true)));

            return $pair !== [] && array_all($pair, fn (array $finding): bool => $finding['status'] === 'compatible');
        }));
    }

    /** @return array{key: string, product_id: int, component_type: string, quantity: int, specifications: array<string, mixed>}|null */
    private function reviewedComponent(?Product $product): ?array
    {
        $profile = $product?->componentProfile;
        $revision = $profile?->currentApprovedRevision;
        if ($product === null || $profile?->review_status !== 'approved' || $revision === null) {
            return null;
        }

        return ['key' => (string) $product->id, 'product_id' => $product->id,
            'component_type' => $profile->component_type, 'quantity' => 1, 'specifications' => $revision->specifications];
    }
}
