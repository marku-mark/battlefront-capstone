<?php

namespace App\Services\Chatbot;

use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Models\User;
use Illuminate\Support\Str;

class ChatbotPresentation
{
    /** @param array<string, mixed> $result
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>
     */
    public function build(array $result, array $context, string $question, ?User $customer, string $language): array
    {
        $presentation = $result['presentation'] ?? [
            'intro' => $result['message'], 'products' => [], 'follow_up' => '', 'query' => '',
            'browse_label' => $this->label('catalog', $language),
        ];
        $presentation['actions'] = [];
        $presentation['choices'] = [];
        $presentation['facts'] = [];
        $presentation['clarification'] = isset($context['clarification']) || count($context['knowledge'] ?? []) > 1;
        if (isset($context['shopping_outcome'])) {
            $presentation['outcome'] = $context['shopping_outcome'];
            if (in_array($context['shopping_outcome'], ['clarify', 'evidence_gap'], true)) {
                return ['intro' => $result['message'], 'products' => [], 'facts' => [], 'choices' => [], 'actions' => [],
                    'clarification' => $context['shopping_outcome'] === 'clarify', 'outcome' => $context['shopping_outcome']];
            }
        }
        if (app(ClassifyChatbotInquiry::class)->containsSensitiveInput($question)) {
            return $presentation;
        }
        $productRows = $context['products'] ?? [];
        if ($result['category']->value === 'product' && is_array($productRows) && $productRows !== [] && ! $presentation['clarification']
            && ! str_contains($result['message'], 'Which product')) {
            $products = array_values(collect(array_filter($productRows, 'is_array'))->unique('id')->take(6)->all());
            $intro = $this->withoutProductFields($presentation['intro'], $products, $language);
            $intro = preg_replace('/(?:^|\R)\s*(?:[-*•]|\d+[.)])\s*$/u', '', $intro) ?? $intro;
            $constraints = $context['selection_constraints'] ?? [];
            $wording = app(ChatbotReplyWording::class);
            $refinement = $wording->refinement($question, $constraints);
            $brandCleared = ($result['source'] ?? 'fallback') === 'fallback' && $constraints !== []
                && ($constraints['brand'] ?? '') === '' && ($constraints['excluded_brands'] ?? []) === []
                && preg_match('/^\s*any brand[.!?]?\s*$/iu', app(ChatbotLanguage::class)->canonical($question)) === 1;
            $presentation['intro'] = $brandCleared ? $this->catalogOpening($language, anyBrand: true)
                : (trim($intro) !== '' ? trim($intro) : $this->catalogOpening($language));
            if (($result['source'] ?? 'fallback') === 'fallback' && ($constraints['price']['sort'] ?? null) === null) {
                $rankingIntro = app(ChatbotLocalizedResponse::class)->text('Here are the matching available catalog products, ordered by relevance, with main products first.', $language);
                if (str_starts_with($presentation['intro'], $rankingIntro)) {
                    $presentation['intro'] = $this->catalogOpening($language).substr($presentation['intro'], strlen($rankingIntro));
                }
            }
            if (($result['source'] ?? 'fallback') === 'fallback' && ($constraints['use_case'] ?? '') !== ''
                && ($refinement !== null || $wording->shoppingRequest($question) !== null)) {
                $presentation['intro'] = $wording->suitabilityNotice($language);
                $presentation['_shopping_reply'] = true;
            }
            $presentation['products'] = array_map(function (array $product) use ($language): array {
                $quantity = $product['inventory']['quantity'] ?? null;
                $service = ($product['category'] ?? null) === 'Service';
                $linkAvailable = $this->productPageAvailable($product);
                $status = match ($product['inventory']['status'] ?? null) {
                    'in_stock' => $service ? 'Available at Sagay' : 'In stock at Sagay',
                    'low_stock' => $service ? 'Available at Sagay' : 'Low stock at Sagay',
                    'out_of_stock' => $service ? 'Unavailable at Sagay' : 'Out of stock at Sagay',
                    default => 'Stock is unconfirmed',
                };
                $stock = app(ChatbotLocalizedResponse::class)->text($status, $language);
                if (! $service && is_int($quantity) && $quantity >= 0) {
                    $stock .= match ($language) {
                        'tl' => " — {$quantity} ang available",
                        'ceb' => " — {$quantity} ang available",
                        'hil' => " — {$quantity} ang available",
                        default => " — {$quantity} available",
                    };
                }
                $notice = $product['demo_notice'] ?? null;
                if ($notice === null && ($product['category'] ?? null) === 'Laptops & Desktops'
                    && preg_match('/\b(?:barebones?|no ram|no hdd|no ssd|no os)\b/iu', $product['name'])) {
                    $notice = app(ChatbotLocalizedResponse::class)->text('Confirm the missing parts or operating system before buying.', $language);
                }

                return [
                    'id' => $product['id'],
                    'name' => $product['name'],
                    'price' => $product['discount_price'] ?? $product['price'] ?? null,
                    'unavailable_price' => $this->unavailablePrice($language),
                    'stock' => $stock,
                    'link_available' => $linkAvailable,
                    'labels' => match ($language) {
                        'tl' => ['name' => 'Pangalan ng produkto', 'price' => 'Presyo', 'stock' => 'Katayuan ng stock', 'view' => $linkAvailable ? 'Tingnan ang produkto' : 'Hindi available ang pahina ng produkto'],
                        'ceb' => ['name' => 'Ngalan sa produkto', 'price' => 'Presyo', 'stock' => 'Kahimtang sa stock', 'view' => $linkAvailable ? 'Tan-awa ang produkto' : 'Dili available ang pahina sa produkto'],
                        'hil' => ['name' => 'Ngalan sang produkto', 'price' => 'Presyo', 'stock' => 'Kahimtangan sang stock', 'view' => $linkAvailable ? 'Tan-awa ang produkto' : 'Indi available ang pahina sang produkto'],
                        default => ['name' => 'Product name', 'price' => 'Price', 'stock' => 'Availability', 'view' => $linkAvailable ? 'View Product' : 'Product page unavailable'],
                    },
                    'notice' => $notice,
                ];
            }, $products);
        }
        if (count($context['products'] ?? []) === 1 && $presentation['products'] === [] && ! $presentation['clarification']) {
            $product = $context['products'][0];
            $attributes = app(ChatbotLanguage::class)->interpret($question)['attributes'];
            if (($attributes === [] || in_array('price', $attributes, true)) && is_numeric($product['price'] ?? null)) {
                $presentation['facts'][] = ['label' => $product['name'], 'value' => 'PHP '.number_format((float) ($product['discount_price'] ?? $product['price']), 2)];
            }
            if ($attributes === [] || in_array('stock', $attributes, true)) {
                $status = match ($product['inventory']['status'] ?? null) {
                    'in_stock' => 'In stock at Sagay', 'low_stock' => 'Low stock at Sagay',
                    'out_of_stock' => 'Out of stock at Sagay', default => 'Stock is unconfirmed',
                };
                $presentation['facts'][] = ['label' => $product['name'], 'value' => app(ChatbotLocalizedResponse::class)->text($status, $language)];
            }
            if (isset($product['demo_notice'])) {
                $presentation['facts'][] = ['label' => $product['name'], 'value' => $product['demo_notice']];
            }
        }
        if (! $presentation['clarification'] && ($context['products'] ?? []) !== []) {
            foreach (array_slice($context['products'] ?? [], 0, 6) as $product) {
                if (isset($product['id']) && $this->productPageAvailable($product)) {
                    $presentation['actions'][] = ['kind' => 'product', 'id' => $product['id'], 'label' => $product['name'], 'view_label' => $this->label('product', $language)];
                }
            }
        }
        $kind = match ($result['category']->value) {
            'unsupported' => 'catalog',
            'product' => 'catalog',
            'store' => 'branches',
            'order' => $customer === null ? 'login' : 'orders',
            default => preg_match('/\bpc builder\b/iu', $question) === 1 ? 'builder'
                : (preg_match('/\b(?:products?|catalog|search|filter)\b/iu', $question) === 1 ? 'catalog'
                : (preg_match('/\b(?:order|payment|refund|return|cancel|delivery)\b/iu', app(ChatbotLanguage::class)->canonical($question)) === 1
                    ? ($customer === null ? 'login' : 'orders') : null)),
        };
        if ($result['message'] === app(ChatbotLocalizedResponse::class)->text(ChatbotCatalogAdvice::COMPATIBILITY_UNAVAILABLE, $language)) {
            $kind = 'builder';
        } elseif ($result['category']->value === 'faq' && in_array(app(ClassifyChatbotInquiry::class)->execute($question)['rule_topic'], ['payment_methods', 'delivery_quote'], true)) {
            $kind = null;
        }
        if ($kind !== null) {
            $catalogQuery = ($kind === 'catalog' && $result['category']->value === 'product' && $productRows !== [])
                ? ($context['search_query'] ?? $productRows[0]['category'] ?? preg_replace('/\b(?:what|is|the|price|prices|cost|stock|availability|available|of|do|you|have|please|show|me)\b/iu', ' ', app(ChatbotLanguage::class)->canonical($question)))
                : '';
            $presentation['actions'][] = ['kind' => $kind, 'label' => $this->label($kind, $language),
                'query' => mb_substr(trim($catalogQuery ?? '', " \t\n\r\0\x0B?.!"), 0, 200)];
        }
        if ($result['category']->value === 'product' && count($context['products'] ?? []) > 1
            && str_contains($result['message'], 'Which product')) {
            foreach (array_slice($context['products'], 0, 3) as $product) {
                $presentation['choices'][] = ['label' => $product['name'], 'question' => $product['name']];
            }
        }
        if (count($context['knowledge'] ?? []) > 1) {
            foreach (array_slice($context['knowledge'], 0, 3) as $faq) {
                $presentation['choices'][] = ['label' => $faq['question_pattern'], 'question' => $faq['question_pattern']];
            }
        }
        $filters = $context['selection_constraints'] ?? [];
        if ($filters !== []) {
            $values = array_values(array_filter([$filters['brand'] ?? '', $filters['capacity'] ?? '', $filters['use_case'] ?? '', $filters['branch'] ?? '']));
            foreach (['minimum' => ['above', 'at least'], 'maximum' => ['under', 'up to']] as $bound => [$strict, $inclusive]) {
                if (isset($filters['price'][$bound])) {
                    $values[] = app(ChatbotLocalizedResponse::class)->text(($filters['price'][$bound.'_inclusive'] ?? true) ? $inclusive : $strict, $language)
                        .' PHP '.number_format((float) $filters['price'][$bound], 2);
                }
            }
            if (($filters['excluded_brands'] ?? []) !== []) {
                $values[] = app(ChatbotLocalizedResponse::class)->text('Excluding', $language).' '.implode(', ', $filters['excluded_brands']);
            }
            if ($values !== []) {
                $presentation['facts'][] = ['label' => app(ChatbotLocalizedResponse::class)->text('Your filters', $language), 'value' => implode(' · ', $values)];
            }
            $brandRecovery = ! array_key_exists('recovery_options', $context) || in_array('brand', $context['recovery_options'], true);
            $brandOnly = ($filters['category_key'] ?? null) === 'other' && ($filters['brand'] ?? '') !== ''
                && in_array(mb_strtolower(trim($filters['search_query'] ?? '')), ['', mb_strtolower($filters['brand'])], true);
            $budgetRecovery = ! array_key_exists('recovery_options', $context) || in_array('budget', $context['recovery_options'], true);
            if ($brandRecovery && ! $brandOnly && (($filters['brand'] ?? '') !== '' || ($filters['excluded_brands'] ?? []) !== [])) {
                $presentation['choices'][] = ['label' => app(ChatbotLocalizedResponse::class)->text('Any brand', $language), 'question' => app(ChatbotLocalizedResponse::class)->text('Any brand', $language)];
            }
            if ($budgetRecovery && (isset($filters['price']['minimum']) || isset($filters['price']['maximum']))) {
                $presentation['choices'][] = ['label' => app(ChatbotLocalizedResponse::class)->text('Any price', $language), 'question' => app(ChatbotLocalizedResponse::class)->text('Any price', $language)];
            }
            if (array_key_exists('recovery_options', $context) && ($filters['branch'] ?? '') !== '') {
                $presentation['actions'][] = ['kind' => 'branches', 'label' => $this->label('branches', $language)];
            }
        }
        $presentation['facts'] = array_values(array_filter($presentation['facts'], fn (array $fact): bool => ! str_contains($result['message'], $fact['value'])));

        return $presentation;
    }

    /** @param array<string, mixed> $product */
    private function productPageAvailable(array $product): bool
    {
        return in_array($product['inventory']['status'] ?? null, ['in_stock', 'low_stock'], true);
    }

    /** @param list<array<string, mixed>> $products */
    public function withoutProductFields(string $text, array $products, string $language): string
    {
        $names = array_map(fn (string $name): string => Str::lower(Str::squish($name)), array_column($products, 'name'));
        usort($names, fn (string $first, string $second): int => strlen($second) <=> strlen($first));
        $available = $products !== [] && array_all($products, fn (array $product): bool => $product['link_available'] ?? $this->productPageAvailable($product));
        $notices = [...array_column($products, 'demo_notice'), ...array_column($products, 'notice')];
        $lines = [];
        $inProduct = false;
        foreach (preg_split('/\R/u', $text) ?: [] as $line) {
            $plain = trim(str_replace(['**', "\x60"], '', $line));
            if ($plain !== '' && in_array($plain, $notices, true)) {
                continue;
            }
            if (preg_match('/^(?:[-*•]|\d+[.)])?\s*(?:Product name|Pangalan ng produkto|Ngalan sa produkto|Ngalan sang produkto)\s*:\s*(.+)$/iu', $plain, $match) === 1
                && ($afterName = $this->afterCardName($match[1], $names)) !== null) {
                $inProduct = true;
                if ($afterName !== '') {
                    $lines[] = '';
                    $lines[] = $afterName;
                }

                continue;
            }
            if ($inProduct && preg_match('/^(?:[-*•]|\d+[.)])?\s*(Price|Presyo|Availability|Katayuan ng stock|Kahimtang sa stock|Kahimtangan sang stock|Link)\s*:\s*(.*)$/iu', $plain, $field) === 1) {
                [$value, $rest] = array_pad(preg_split('/(?<=[.!?])\h+(?=[\p{L}*])/u', $field[2], 2) ?: [], 2, '');
                $priceLabel = in_array(Str::lower($field[1]), ['price', 'presyo'], true);
                $price = rtrim($value, '.!');
                if (! $priceLabel || $price === $this->unavailablePrice($language)
                    || preg_match('/^(?:PHP\h*|₱\h*)?\d[\d,]*(?:\.\d{1,2})?$/iu', $price) === 1) {
                    if ($rest !== '') {
                        $lines[] = '';
                        $lines[] = $rest;
                    }

                    continue;
                }
            }
            if ($inProduct) {
                $lines[] = '';
                $inProduct = false;
            }
            $lines[] = $line;
        }

        $paragraphs = preg_split('/\R\s*\R/u', trim(implode("\n", $lines))) ?: [];

        $paragraphs = array_map(function (string $paragraph) use ($names, $language, $available): string {
            $paragraph = $this->condenseAvailabilityList($paragraph, $names, $language, $available);
            $opening = $this->withoutFactListing($paragraph, $names);
            if ($opening !== $paragraph) {
                return $opening;
            }

            $lines = preg_split('/\R/u', $paragraph) ?: [];
            $knownNames = array_filter($names, fn (string $name): bool => $name !== '');
            $nameExpression = implode('|', array_map($this->productNameExpression(...), $knownNames));
            $sentenceBoundary = '(?<=[.!?])\h+(?=(?-i:[\p{Lu}*]))';
            $split = $nameExpression === '' ? '/'.$sentenceBoundary.'/u'
                : '/(?:'.$nameExpression.')(*SKIP)(*F)|'.$sentenceBoundary.'/iu';
            $cleaned = array_map(function (string $line) use ($names, $split): string {
                $sentences = preg_split($split, $line) ?: [];

                $sentences = array_filter($sentences, function (string $sentence) use ($names): bool {
                    $list = preg_replace('/^(?:we (?:carry|stock|offer)|our (?:options|selection) (?:includes?|are)|available models include|kasama rito ang|apil diri ang|lakip diri ang)\s*:?\s+/iu', '', $sentence) ?? $sentence;

                    return ! $this->isProductNameList($list, $names) && ! $this->isProductFactListing($list, $names);
                });

                $sentences = array_map(function (string $sentence) use ($names): string {
                    $opening = $this->withoutFactListing($sentence, $names);
                    if ($opening !== $sentence && str_ends_with($opening, ':')) {
                        $opening = substr($opening, 0, -1).'.';
                    }

                    return $this->withoutLeadingCardPrice($opening, $names);
                }, $sentences);

                return implode(' ', array_filter($sentences, fn (string $sentence): bool => $sentence !== ''));
            }, $lines);

            return implode("\n", array_filter($cleaned, fn (string $line): bool => trim($line) !== ''));
        }, $paragraphs);

        return trim(implode("\n\n", array_filter($paragraphs, fn (string $paragraph): bool => $paragraph !== '')));
    }

    /** @param list<string> $names */
    private function withoutFactListing(string $text, array $names): string
    {
        if ($this->isProductFactListing($text, $names) || $this->isProductNameList($text, $names)) {
            return '';
        }

        $first = null;
        foreach ($names as $name) {
            if (preg_match($this->productNamePattern($name), $text, $match, PREG_OFFSET_CAPTURE) === 1) {
                $first = $first === null ? $match[0][1] : min($first, $match[0][1]);
            }
        }
        if ($first === null || ! $this->isProductFactListing(substr($text, $first), $names)) {
            return $text;
        }

        $opening = trim(substr($text, 0, $first));
        $opening = preg_replace('/(?:^|(?<=[.!?])\s+)(?:Mao kini ang|Mao ni ang|These are|They are|Ang)\s*$/iu', '', $opening) ?? $opening;

        return preg_replace('/(?<=:)\s*(?:the|ang)$/iu', '', $opening) ?? $opening;
    }

    /** @param list<string> $names */
    private function withoutLeadingCardPrice(string $text, array $names): string
    {
        foreach ($names as $name) {
            if ($name === '') {
                continue;
            }

            $pattern = '/^('.$this->productNameExpression($name).')\h+(?:(?:is\h+)?priced\h+at|is|costs?|tag)\h+'
                .'(?:PHP|₱)\h*[\d,]+(?:\.\d{1,2})?\h*(?:,\h*)?\h+(?:and|kag|ug|og|at)\h+(?:(its|it)\h+)?(?=\p{L})/iu';
            $cleaned = preg_replace_callback($pattern, static fn (array $match): string => $match[1].(mb_strtolower($match[2] ?? '') === 'its' ? "'s " : ' '), $text);
            if ($cleaned !== null && $cleaned !== $text) {
                return $cleaned;
            }
        }

        return $text;
    }

    /** @param list<string> $names */
    private function isProductNameList(string $text, array $names): bool
    {
        $plain = preg_replace('/(?:^|\R)\s*(?:[-*•]|\d+[.)])\s+|\*\*|\x60/u', '', trim($text)) ?? $text;
        $matched = false;
        foreach ($names as $name) {
            if ($name !== '') {
                $plain = preg_replace($this->productNamePattern($name), '', $plain, -1, $count) ?? $plain;
                $matched = $matched || $count > 0;
            }
        }

        return $matched && preg_match('/^(?:[\s,;.!:•-]|\b(?:and|kag|ug|og|at)\b)*$/iu', $plain) === 1;
    }

    /**
     * @param  array{intro?: string, products?: array<int, array<string, mixed>>, choices?: array<int, array<string, mixed>>, actions?: array<int, array<string, mixed>>, ...<string, mixed>}  $presentation
     * @return array<string, mixed>
     */
    public function finalize(array $presentation, string $language): array
    {
        $presentation['intro'] = $this->withoutBoldMarkup(trim($presentation['intro'] ?? ''));

        if (($presentation['products'] ?? []) !== []) {
            $products = array_values(collect($presentation['products'])->unique('id')->all());
            $intro = $this->withoutProductFields($presentation['intro'], $products, $language);
            $intro = $this->withoutRepeatedStockEvidence($intro, $products, $language);
            $intro = preg_replace('/(?:^|\R)\s*(?:[-*•]|\d+[.)])\s*$/u', '', $intro) ?? $intro;
            $presentation['intro'] = $this->uniqueParagraphs($intro) ?: $this->catalogOpening($language);
            $presentation['products'] = $products;
        }

        if (($presentation['query'] ?? '') !== '') {
            $presentation['actions'] = array_values(array_filter($presentation['actions'] ?? [], fn (array $action): bool => $action['kind'] !== 'catalog'
                || ($action['query'] ?? '') !== $presentation['query']));
        }

        if (isset($presentation['sections'])) {
            $presentation['sections'] = array_map(fn (array $section): array => $this->finalize($section, $language), $presentation['sections']);
            $localized = app(ChatbotLocalizedResponse::class);
            $scopedSections = 0;
            foreach ($presentation['sections'] as $index => $section) {
                if (($section['products'] ?? []) === [] || ($section['heading'] ?? '') === '') {
                    continue;
                }
                foreach ($section['actions'] as $actionIndex => $action) {
                    if ($action['kind'] === 'catalog' && ($action['query'] ?? '') !== '') {
                        $presentation['sections'][$index]['actions'][$actionIndex]['label'] = sprintf($localized->text('Browse %s', $language), $section['heading']);
                        $scopedSections++;
                        break;
                    }
                }
            }
            if ($scopedSections > 1) {
                $presentation['actions'] = array_values(array_filter($presentation['actions'] ?? [], fn (array $action): bool => $action['kind'] !== 'catalog' || ($action['query'] ?? '') !== ''));
            }
        }

        $presentation['actions'] = collect($presentation['actions'] ?? [])->unique($this->actionDestination(...))->values()->all();
        $seenActions = array_fill_keys(array_map($this->actionDestination(...), $presentation['actions']), true);
        foreach ($presentation['sections'] ?? [] as $index => $section) {
            $actions = [];
            foreach ($section['actions'] as $action) {
                $destination = $this->actionDestination($action);
                if (! isset($seenActions[$destination])) {
                    $actions[] = $action;
                    $seenActions[$destination] = true;
                }
            }
            $presentation['sections'][$index]['actions'] = $actions;
        }

        if (($presentation['follow_up'] ?? '') !== '') {
            $intros = [$presentation['intro'], ...array_column($presentation['sections'] ?? [], 'intro')];
            $presentation['follow_up'] = $this->uniqueParagraphs($this->withoutBoldMarkup($presentation['follow_up']), implode("\n\n", $intros));
        }

        $presentation['choices'] = collect($presentation['choices'] ?? [])->unique('question')->values()->all();

        $localized = app(ChatbotLocalizedResponse::class);
        if ($presentation['intro'] === $localized->text(ChatbotLocalizedResponse::SUPPORTED_TOPICS, $language)
            && ($presentation['follow_up'] ?? '') === '') {
            $presentation['follow_up'] = $localized->text('For example, ask which monitors are available at Sagay.', $language);
        }

        return $presentation;
    }

    private function withoutBoldMarkup(string $text): string
    {
        return preg_replace('/(?<![\p{L}\p{N}*\\\\])\*\*(?![\s*])([^*\r\n]+?)(?<!\s)\*\*(?![\p{L}\p{N}*])/u', '$1', $text) ?? $text;
    }

    /** @param array<string, mixed> $action */
    private function actionDestination(array $action): string
    {
        return match ($action['kind']) {
            'catalog' => 'catalog:'.($action['query'] ?? ''),
            'product' => 'product:'.($action['id'] ?? ''),
            default => $action['kind'],
        };
    }

    /** @param list<array<string, mixed>> $products */
    private function withoutRepeatedStockEvidence(string $intro, array $products, string $language): string
    {
        $quantityLabel = 'Available quantity: ';
        $localizedLabel = app(ChatbotLocalizedResponse::class)->text($quantityLabel, $language);
        $labels = array_unique(array_map(fn (string $label): string => trim($label), [$quantityLabel, $localizedLabel]));
        $repeated = [];

        foreach (array_column($products, 'stock') as $stock) {
            if (preg_match('/^(.+)\h+[—–-]\h+([0-9]+)\h+(?:ang\h+)?available$/iu', $stock, $match) !== 1) {
                continue;
            }
            $repeated[] = Str::lower(Str::squish($stock));
            foreach ($labels as $label) {
                $status = Str::lower(Str::squish($match[1]));
                $quantity = Str::lower(Str::squish($label.' '.$match[2]));
                $repeated[] = $status.'. '.$quantity;
                $repeated[] = $status.' '.$quantity;
            }
        }

        return implode("\n\n", array_filter(preg_split('/\R\h*\R/u', $intro) ?: [], function (string $paragraph) use ($repeated): bool {
            $plain = str_replace('**', '', $paragraph);
            $plain = preg_replace('/^\h*(?:[-*•]|\d+[.)])\h+/mu', '', $plain) ?? $plain;
            $plain = preg_replace('/\h*:\h*/u', ': ', $plain) ?? $plain;

            return ! in_array(rtrim(Str::lower(Str::squish($plain)), '.!'), $repeated, true);
        }));
    }

    private function uniqueParagraphs(string $text, string $alreadyShown = ''): string
    {
        $normalize = static function (string $paragraph): string {
            $plain = str_replace('**', '', $paragraph);
            $plain = preg_replace('/^\h*(?:[-*•]|\d+[.)])\h+/mu', '', $plain) ?? $plain;

            return Str::lower(Str::squish($plain));
        };
        $seen = array_fill_keys(array_map($normalize, preg_split('/\R\h*\R/u', $alreadyShown) ?: []), true);
        $unique = [];
        foreach (preg_split('/\R\h*\R/u', trim($text)) ?: [] as $paragraph) {
            $key = $normalize($paragraph);
            if (! isset($seen[$key])) {
                $seen[$key] = true;
                $unique[] = $paragraph;
            }
        }

        return implode("\n\n", $unique);
    }

    /** @param list<string> $names */
    private function condenseAvailabilityList(string $paragraph, array $names, string $language, bool $available): string
    {
        $names = array_values(array_filter($names, fn (string $name): bool => $name !== ''));
        if ($names === []) {
            return $paragraph;
        }

        $name = '(?:\*\*)?(?:'.implode('|', array_map($this->productNameExpression(...), $names)).')(?:\*\*)?';
        $price = '(?:(?:PHP|₱)\s*|(?:price|presyo)\s*:\s*(?:(?:PHP|₱)\s*)?)[\d,]+(?:\.\d{1,2})?';
        $entry = $name.'(?:\s*\('.$price.'\))?';
        $join = '(?:\s*[,;]\s*(?:(?:and|kag|ug|og|at)\s+)?|\s+(?:and|kag|ug|og|at)\s+)';
        $list = $entry.'(?:'.$join.$entry.')*';
        $lead = '(?:(?:yes|oo|huo),?\s+)?(?:we\s+(?:have|stock)|may\s+ara\s+kami(?:\s+sang)?|(?:naa|aduna)\s+(?:kami|mi)(?:\s+(?:nga|og|ug))?|(?:meron|mayroon)(?:\s+po)?\s+kaming|may\s+stock)';
        $location = '(?:available\s+|in stock\s+)?(?:at|in|sa|diri sa|dinhi sa|dito sa)\s+(?:(?:the|among|aming|amon)\s+)?(?:branch sa\s+)?Sagay(?:\s+(?:City|branch))?';
        if ($language === 'hil') {
            $count = '(?:[0-9]+|isa|duha|tatlo|apat|lima|anom|pito|walo|siyam|napulo)';
            $stockEntry = $name.'\h*\('.$count.'\h+ka\h+(?:stock|unit(?:s)?|buok|bilog)\)';
            $stockList = $stockEntry.'(?:'.$join.$stockEntry.')*';
            $stockOpening = '/^(?:huo,\h+)?may\h+y?ara\h+(?:man\h+)?kami\h+sang\h+'.$stockList.'\h+'.$location.'(?:[.!](?=\s|$)|$)/iu';
            $cleaned = preg_replace_callback($stockOpening, fn (): string => $available
                ? app(ChatbotLocalizedResponse::class)->text('These matching products are available at the Sagay branch.', $language)
                : $this->catalogOpening($language), $paragraph, 1);
            if ($cleaned !== null && $cleaned !== $paragraph) {
                return $cleaned;
            }
        }
        $listLead = '(?:'.$lead.'|here\s+(?:are|is)|narito|ania|ari)\b[^.!?\r\n:]*:';
        $pattern = '/^(?:(?<intro>'.$listLead.')\s*'.$list.'|'
            .$lead.'\s+'.$list.'(?:\s+(?<stock>'.$location.'|in stock))?)(?:[.!](?=\s|$)|$)/iu';

        return preg_replace_callback($pattern, function (array $match) use ($language): string {
            if (($match['intro'] ?? '') !== '') {
                return $match['intro'];
            }

            if (! isset($match['stock'])) {
                return $this->catalogOpening($language);
            }

            $opening = 'These matching products are available at the Sagay branch.';
            $localized = app(ChatbotLocalizedResponse::class)->text($opening, $language);

            return $language !== 'en' && $localized === $opening ? $this->catalogOpening($language) : $localized;
        }, $paragraph, 1) ?? $paragraph;
    }

    private function catalogOpening(string $language, bool $anyBrand = false): string
    {
        if ($anyBrand) {
            return match ($language) {
                'tl' => 'Narito po ang mga tugmang produkto mula sa anumang brand.',
                'ceb' => 'Ania ang mga produkto nga mohaom sa imong gipangita, bisan unsang brand.',
                'hil' => 'Ari ang mga produkto nga nagaigo sa imo ginapangita, bisan ano nga brand.',
                default => 'Here are the products matching your request across brands.',
            };
        }

        return match ($language) {
            'tl' => 'Narito po ang mga produktong tugma sa hinahanap ninyo.',
            'ceb' => 'Ania ang mga produkto nga mohaom sa imong gipangita.',
            'hil' => 'Ari ang mga produkto nga nagaigo sa imo ginapangita.',
            default => 'Here are the products matching your request.',
        };
    }

    private function productNameExpression(string $name): string
    {
        $name = preg_replace('/["\'“”‘’]+$/u', '', str_replace('\\ ', ' ', $name)) ?? $name;

        $space = '(?:'.preg_quote('\\', '/').')?\s+';

        return implode($space, array_map(fn (string $word): string => preg_quote($word, '/'), explode(' ', $name))).'["\'“”‘’]*';
    }

    /** @param list<string> $names */
    private function afterCardName(string $text, array $names): ?string
    {
        foreach ($names as $name) {
            if ($name !== '' && preg_match('/^'.$this->productNameExpression($name).'(?:[.!?]\h+(.+)|[.!?])?$/iu', trim($text), $match) === 1) {
                return $match[1] ?? '';
            }
        }

        return null;
    }

    private function productNamePattern(string $name): string
    {
        return '/'.$this->productNameExpression($name).'/iu';
    }

    /** @param list<string> $names */
    private function isProductFactListing(string $text, array $names): bool
    {
        $matched = false;
        foreach ($names as $name) {
            $pattern = $this->productNamePattern($name);
            if ($name !== '' && preg_match($pattern, $text) === 1) {
                $text = preg_replace($pattern, ' ', $text) ?? $text;
                $matched = true;
            }
        }
        if (! $matched || preg_match('/(?:PHP|₱|\b(?:stock|available|availability|presyo|quantity)\b|\b\d+\h+(?:units?|(?:ka\h+)?(?:buok|bilog)|piraso(?:ng)?)\b)/iu', $text) !== 1) {
            return false;
        }
        $words = preg_split('/[^\p{L}]+/u', mb_strtolower($text), flags: PREG_SPLIT_NO_EMPTY) ?: [];
        if ($words === ['stock', 'details']) {
            return true;
        }
        $factWords = ['php', 'is', 'are', 'the', 'and', 'at', 'in', 'stock', 'out', 'of', 'low', 'sagay', 'city',
            'price', 'priced', 'cost', 'costs', 'listed', 'selling', 'current', 'currently', 'discount', 'with', 'has', 'have', 'units', 'unit', 'there',
            'available', 'availability', 'quantity', 'only', 'remaining', 'left', 'ang', 'sa', 'sang', 'ng', 'ay', 'kay',
            'amo', 'presyo', 'kantidad', 'nagkantidad', 'may', 'ara', 'yara', 'mayroong', 'meron', 'naa', 'aduna', 'adunay', 'ka', 'piraso',
            'nga', 'tag', 'ug', 'og', 'kag', 'at', 'na', 'lang', 'nabilin', 'kadaghanon', 'kadamuon', 'bilang',
            'yes', 'no', 'oo', 'huo', 'wala', 'walang', 'naay', 'buok', 'bilog', 'pirasong', 'pa'];

        return $words !== [] && array_diff($words, $factWords) === [];
    }

    public function label(string $kind, string $language): string
    {
        $labels = [
            'product' => ['View Product', 'Tan-awa ang produkto', 'Tingnan ang produkto', 'Tan-awa ang produkto'],
            'catalog' => ['Browse products', 'Tan-awa ang mga produkto', 'Tingnan ang mga produkto', 'Tan-awa ang mga produkto'],
            'branches' => ['View branches', 'Tan-awa ang mga branch', 'Tingnan ang mga branch', 'Tan-awa ang mga branch'],
            'orders' => ['View your orders', 'Tan-awa ang imong mga order', 'Tingnan ang iyong mga order', 'Tan-awa ang imo mga order'],
            'login' => ['Sign in', 'Sign in', 'Mag-sign in', 'Mag-sign in'],
            'builder' => ['Open PC Builder', 'Ablihi ang PC Builder', 'Buksan ang PC Builder', 'Abrihi ang PC Builder'],
        ];

        return $labels[$kind][array_search($language, ['en', 'ceb', 'tl', 'hil'], true) ?: 0] ?? $kind;
    }

    private function unavailablePrice(string $language): string
    {
        return match ($language) {
            'ceb' => 'Walay kumpirmadong presyo',
            'tl' => 'Walang kumpirmadong presyo',
            'hil' => 'Wala sing kumpirmado nga presyo',
            default => 'Price unavailable',
        };
    }

    /** @param array<string, mixed> $presentation */
    public function plainText(array $presentation, string $fallback): string
    {
        $sections = [...($presentation['sections'] ?? []), $presentation];

        $blocks = array_map(function (array $section): string {
            $facts = array_map(fn (array $fact): string => $fact['label'].': '.$fact['value'], $section['facts'] ?? []);
            $blocks = array_map(function (array $product): string {
                $price = is_numeric($product['price']) ? 'PHP '.number_format((float) $product['price'], 2) : $product['unavailable_price'];

                return $product['labels']['name'].': '.$product['name']."\n"
                    .$product['labels']['price'].': '.$price."\n"
                    .$product['labels']['stock'].': '.$product['stock']."\n"
                    .'Link: '.$product['labels']['view'].(($product['link_available'] ?? true) ? ' '.route('products.show', $product['id'], absolute: false) : '')
                    .(! empty($product['notice']) ? "\n".$product['notice'] : '');
            }, $section['products'] ?? []);

            return implode("\n\n", array_filter([
                isset($section['heading']) ? $section['heading'].':' : '',
                $section['intro'] ?? '',
                $facts === [] ? '' : implode("\n", $facts),
                ...$blocks,
                $section['follow_up'] ?? '',
            ], fn (string $block): bool => trim($block) !== ''));
        }, $sections);

        $text = implode("\n\n", array_filter($blocks, fn (string $block): bool => trim($block) !== ''));

        return $text === '' ? $fallback : $text;
    }
}
