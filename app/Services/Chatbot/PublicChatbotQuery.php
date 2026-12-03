<?php

namespace App\Services\Chatbot;

use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Models\Branch;
use App\Models\Product;
use App\Repositories\Catalog\CatalogSearchIntent;

class PublicChatbotQuery
{
    private const TERMS = [
        'product', 'products', 'catalog', 'price', 'stock', 'availability', 'available',
        'budget', 'affordable', 'cheap', 'gaming', 'graphics', 'card', 'gpu', 'cpu',
        'processor', 'motherboard', 'memory', 'ram', 'storage', 'ssd', 'hdd', 'nvme',
        'power', 'supply', 'psu', 'case', 'cooler', 'monitor', 'keyboard', 'mouse',
        'headset', 'speaker', 'network', 'router', 'laptop', 'desktop', 'computer',
        'compatible', 'compatibility', 'recommend', 'suggest', 'alternative',
        'specifications', 'specs', 'details', 'socket', 'ddr4', 'ddr5', 'am4', 'am5', 'intel', 'amd', 'ryzen', 'nvidia',
        'geforce', 'radeon', 'rtx', 'gtx', 'order', 'status', 'tracking', 'payment',
        'delivery', 'pickup', 'refund', 'return', 'cancellation', 'store', 'branch',
        'location', 'hours', 'contact', 'warranty', 'repair', 'gcash', 'maya', 'cod',
        'editing', 'video', 'rendering', 'streaming', 'office', 'school', 'programming',
        'portable', 'quiet', 'wireless', 'wired', 'compare', 'comparison', 'difference',
        'cheaper', 'cheapest', 'capacity', 'performance',
        'choose', 'best', 'buy',
        'search', 'filter', 'browse', 'wishlist', 'save', 'saved', 'build', 'builder', 'pc',
        'account', 'history', 'real', 'time', 'share', 'sharing', 'template', 'templates', 'navigation',
        'shop', 'help', 'purchase', 'stuck',
    ];

    public function __construct(private ChatbotLanguage $language) {}

    public function minimize(string $message): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($this->language->canonical($message))) ?: [];
        $terms = array_values(array_unique(array_intersect($words, [...self::TERMS, ...CatalogSearchIntent::publicTerms()])));

        return implode(' ', array_slice($terms, 0, 20));
    }

    /** @param array<string, mixed> $constraints
     * @return array<string, mixed> */
    public function rememberedConstraints(array $constraints): array
    {
        $public = [];
        foreach ([
            'category_key' => ChatbotUnderstandingAgent::CATEGORIES,
            'intent' => array_diff(ChatbotUnderstandingAgent::INTENTS, ['private']),
            'product_role' => ['main', 'accessory', 'any'],
            'availability' => ['any', 'in_stock'],
            'shopping_goal' => ChatbotShoppingDecision::GOALS,
        ] as $field => $allowed) {
            if (in_array($constraints[$field] ?? null, $allowed, true)) {
                $public[$field] = $constraints[$field];
            }
        }
        if (is_array($constraints['shopping_pending'] ?? null)) {
            $public['shopping_pending'] = array_values(array_intersect(ChatbotShoppingDecision::INPUTS, $constraints['shopping_pending']));
        }
        if (($constraints['flexible_budget'] ?? false) === true) {
            $public['flexible_budget'] = true;
        }
        $brand = is_string($constraints['brand'] ?? null) ? $constraints['brand'] : '';
        $exclusions = is_array($constraints['excluded_brands'] ?? null) ? array_slice($constraints['excluded_brands'], 0, 6) : [];
        $brands = array_filter([$brand, ...$exclusions], fn (mixed $value): bool => is_string($value) && $value !== '' && mb_strlen($value) <= 80);
        if ($brands !== []) {
            $publishedBrands = Product::query()->customerEligible()->whereIn('brand', $brands)->distinct()->pluck('brand')
                ->filter(fn (mixed $value): bool => is_string($value))->keyBy(fn (string $value): string => mb_strtolower($value));
            $public['brand'] = $publishedBrands->get(mb_strtolower($brand), '');
            $public['excluded_brands'] = array_values(array_unique(array_filter(array_map(
                fn (mixed $value): mixed => is_string($value) ? $publishedBrands->get(mb_strtolower($value)) : null,
                $exclusions,
            ))));
        }
        $branch = $constraints['branch'] ?? null;
        if (is_string($branch) && $branch !== '' && mb_strlen($branch) <= 100) {
            $name = mb_strtolower(trim($branch));
            if (Branch::query()->published()->where(fn ($query) => $query
                ->whereRaw('LOWER(city) IN (?, ?)', [$name, $name.' city'])
                ->orWhereRaw('LOWER(name) = ?', [$name]))->exists()) {
                $public['branch'] = trim($branch);
            }
        }
        if (is_string($constraints['capacity'] ?? null) && preg_match('/^\d{1,6}(?:\.\d{1,2})?\s*(?:MB|GB|TB)$/iD', $constraints['capacity'])) {
            $public['capacity'] = $constraints['capacity'];
        }
        if (is_string($constraints['use_case'] ?? null)) {
            $public['use_case'] = $this->minimize($constraints['use_case']);
        }
        foreach (['minimum', 'maximum'] as $bound) {
            $amount = $constraints['price'][$bound] ?? null;
            if ((is_string($amount) || is_int($amount)) && preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', (string) $amount)) {
                $public['price'][$bound] = $amount;
                $public['price'][$bound.'_inclusive'] = ($constraints['price'][$bound.'_inclusive'] ?? true) === true;
            }
        }
        if (in_array($constraints['price']['sort'] ?? null, ['asc', 'desc'], true)) {
            $public['price']['sort'] = $constraints['price']['sort'];
        }

        return $public;
    }
}
