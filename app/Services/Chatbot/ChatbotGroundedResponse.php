<?php

namespace App\Services\Chatbot;

use Illuminate\Support\Facades\Log;

class ChatbotGroundedResponse
{
    public const int MAX_EVIDENCE_IDS = 6;

    public const int MAX_CLAIMS = 12;

    private const string CURRENCY_AMOUNT = '/(?:PHP|\x{20B1})\s*([\d,]+(?:\.\d{1,2})?)/iu';

    /**
     * @param  array<string, mixed>  $context
     * @return array<string, array<string, string>>
     */
    public function typedFacts(array $context): array
    {
        $facts = [];
        if (isset($context['parts'])) {
            foreach ($context['parts'] as $part) {
                foreach ($this->typedFacts($part['context']) as $id => $fields) {
                    $facts[$part['id'].':'.$id] = $fields;
                }
            }

            return $facts;
        }

        foreach (array_slice($context['products'] ?? [], 0, 6) as $index => $product) {
            $price = $product['discount_price'] ?? $product['price'] ?? null;
            if (! is_string($product['name'] ?? null) || ! is_numeric($price)) {
                continue;
            }

            $fields = $this->scalarFacts(array_intersect_key($product, array_flip(['name', 'brand', 'category'])));
            $fields['price_php'] = number_format((float) $price, 2, '.', '');
            $stock = $product['inventory']['status'] ?? null;
            $demo = $product['is_demo'] ?? false;
            $fields['availability_sagay'] = ! $demo && in_array($stock, ['in_stock', 'low_stock', 'out_of_stock'], true) ? $stock : 'unknown';
            $quantity = $product['inventory']['quantity'] ?? null;
            if (! $demo && $fields['availability_sagay'] !== 'unknown' && is_int($quantity) && $quantity >= 0) {
                $fields['quantity_sagay'] = (string) $quantity;
            }
            if (($product['specification_review_status'] ?? null) === 'approved') {
                foreach ($this->scalarFacts($product['approved_specifications'] ?? []) as $field => $value) {
                    $fields['specification.'.$field] = $value;
                }
            }
            $facts['product:'.($product['id'] ?? $index)] = $fields;
        }

        foreach (array_slice($context['branches'] ?? [], 0, 6) as $index => $branch) {
            $facts['branch:'.$index] = $this->scalarFacts(array_intersect_key($branch,
                array_flip(['name', 'city', 'address', 'contact_number', 'email', 'operating_hours'])));
        }

        if (is_array($context['compatibility'] ?? null)) {
            $compatibility = $context['compatibility'];
            $fields = $this->scalarFacts(array_intersect_key($compatibility, array_flip(['status', 'estimated_power_w'])));
            foreach (array_slice($compatibility['findings'] ?? [], 0, 24) as $index => $finding) {
                if (is_string($finding['status'] ?? null)) {
                    $fields['finding.'.$index.'.status'] = $finding['status'];
                }
            }
            $facts['compatibility:summary'] = $fields;
        }

        return $facts;
    }

    /** @param array<string, mixed> $values
     * @return array<string, string>
     */
    private function scalarFacts(array $values): array
    {
        $fields = [];
        foreach ($values as $key => $value) {
            if (is_scalar($value) && trim((string) $value) !== '') {
                $fields[$key] = is_bool($value) ? 'true' : (string) $value;
            } elseif ($value === false) {
                $fields[$key] = 'false';
            }
        }

        return $fields;
    }

    /** @param array<array-key, mixed> $selection
     * @param array<string, array<string, string>> $facts */
    public function validTypedClaims(array $selection, array $facts): bool
    {
        return $this->typedClaimFailure($selection, $facts) === null;
    }

    /** @param array<array-key, mixed> $selection
     * @param array<string, array<string, string>> $facts */
    public function typedClaimFailure(array $selection, array $facts): ?string
    {
        $claims = $selection['claims'] ?? null;
        $ids = $selection['evidence_ids'] ?? null;
        $answer = $selection['answer'] ?? null;
        if (! is_array($claims) || ! array_is_list($claims) || count($claims) > self::MAX_CLAIMS || ! is_array($ids) || ! is_string($answer)) {
            return 'invalid_shape';
        }

        $seen = [];
        $coveredAmounts = [];
        foreach ($claims as $claim) {
            if (! is_array($claim) || count($claim) !== 4
                || ! is_string($id = $claim['evidence_id'] ?? null)
                || ! is_string($field = $claim['field'] ?? null)
                || ! is_string($value = $claim['value'] ?? null)
                || ! is_string($excerpt = $claim['excerpt'] ?? null)) {
                return 'invalid_shape';
            }
            if (! in_array($id, $ids, true) || ($facts[$id][$field] ?? null) !== $value) {
                return 'evidence_mismatch';
            }
            if (trim($excerpt) === '' || mb_strlen($excerpt) > 300 || ($excerptOffset = strpos($answer, $excerpt)) === false) {
                return 'invalid_excerpt';
            }
            if (isset($seen[$id][$field])) {
                return 'duplicate_claim';
            }

            if ($field === 'price_php') {
                if (preg_match_all(self::CURRENCY_AMOUNT, $excerpt, $amounts, PREG_OFFSET_CAPTURE) !== 1
                    || number_format((float) str_replace(',', '', $amounts[1][0][0]), 2, '.', '') !== $value) {
                    return 'currency_mismatch';
                }
                $coveredAmounts[$excerptOffset + $amounts[0][0][1]] = true;
            }
            $seen[$id][$field] = true;
        }

        if (preg_match_all(self::CURRENCY_AMOUNT, $answer, $amounts, PREG_OFFSET_CAPTURE) === false) {
            return 'invalid_shape';
        }

        return array_all($amounts[0], fn (array $amount): bool => isset($coveredAmounts[$amount[1]])) ? null : 'uncovered_currency';
    }

    /** @param array<string, mixed> $context
     * @return array<string, string> */
    public function conversationalEvidence(array $context, bool $typed = false): array
    {
        if (isset($context['parts'])) {
            $evidence = [];
            foreach ($context['parts'] as $part) {
                foreach ($this->conversationalEvidence($part['context'], $typed) as $id => $text) {
                    $evidence[$part['id'].':'.$id] = $text;
                }
            }

            return $evidence;
        }
        $evidence = $this->evidence($context);
        foreach (['no_match_message', 'branch_availability_message'] as $field) {
            if (is_string($context[$field] ?? null) && $context[$field] !== '') {
                $outcome = $field === 'no_match_message' && $typed
                    ? 'No available products matched the verified selection constraints.'
                    : $context[$field];
                $evidence['selection:'.$field] = 'Authoritative retrieval outcome: '.$outcome;
            }
        }
        if (isset($context['price_selection'])) {
            $evidence['selection:ranking'] = 'Authoritative selection order and PHP price scope; catalog extrema apply only to the matching eligible catalog, selected_products only to the referenced selection: '.json_encode($context['price_selection'], JSON_THROW_ON_ERROR);
        }
        foreach (array_slice($context['branches'] ?? [], 0, 6) as $index => $branch) {
            $evidence['branch:'.$index] = 'Published branch information: '.json_encode($branch, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        foreach (array_slice($context['knowledge'] ?? [], 0, 1) as $index => $faq) {
            $evidence['faq:'.$index] = 'Approved answer: '.($faq['response_template'] ?? '');
        }
        if (is_string($context['guidance'] ?? null) && $context['guidance'] !== '') {
            $evidence['policy:guidance'] = 'Authoritative application guidance: '.$context['guidance'];
        }
        foreach (array_slice($context['products'] ?? [], 0, 6) as $index => $product) {
            $id = 'product:'.($product['id'] ?? $index);
            if (! isset($evidence[$id])) {
                continue;
            }
            $displayFields = $typed ? ['brand', 'category'] : ['brand', 'category', 'description'];
            foreach ($displayFields as $field) {
                if (is_string($product[$field] ?? null) && trim($product[$field]) !== '') {
                    $evidence[$id] .= ' Catalog '.$field.': '.mb_substr(strip_tags($product[$field]), 0, $field === 'description' ? 500 : 120).'.';
                }
            }
            if (($product['specification_review_status'] ?? null) === 'approved' && ($product['approved_specifications'] ?? []) !== []) {
                $evidence[$id] .= ' Approved current specifications: '.json_encode($product['approved_specifications'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR).'.';
            } elseif (array_key_exists('specification_review_status', $product)) {
                $evidence[$id] .= ' Verified technical specifications are unavailable; do not infer performance or compatibility from the name or description.';
            }
            if (preg_match('/\b(?:barebones?|no ram|no hdd|no ssd|no os)\b/iu', $product['name']) === 1) {
                $evidence[$id] .= ' Incomplete system configuration: confirm missing components or operating system with staff.';
            }
        }

        return $evidence;
    }

    /** @param array<string, mixed> $context
     * @param array<string, mixed> $selection
     * @return array{text: string, section_answers: array<string, string>}|null */
    public function multipartDraft(array $context, array $selection, bool $typed = false): ?array
    {
        $answers = $selection['answers'] ?? null;
        $parts = $context['parts'] ?? [];
        if (array_keys($selection) !== ['answers'] || ! is_array($answers) || ! array_is_list($answers)
            || count($answers) !== count($parts) || count($parts) < 1 || count($parts) > 2) {
            return null;
        }
        $sections = [];
        $sectionAnswers = [];
        foreach ($parts as $index => $part) {
            $answer = $answers[$index];
            if (! is_array($answer) || count($answer) !== ($typed ? 4 : 3) || ($answer['part_id'] ?? null) !== $part['id']
                || ! is_array($answer['evidence_ids'] ?? null) || ! array_is_list($answer['evidence_ids'])) {
                return null;
            }
            if ($typed && ($failure = $this->typedClaimFailure($answer, $this->typedFacts(['parts' => [$part]]))) !== null) {
                $trace = app(ChatbotFailureTrace::class);
                $trace->draftReason = 'invalid_typed_claims';
                $trace->typedClaimFailure = $failure;

                return null;
            }
            $ids = [];
            foreach ($answer['evidence_ids'] as $id) {
                if (! is_string($id) || ! str_starts_with($id, $part['id'].':')) {
                    return null;
                }
                $ids[] = substr($id, strlen($part['id']) + 1);
            }
            $text = $this->draft($this->conversationalEvidence($part['context'], $typed), [
                'answer' => $answer['answer'] ?? null, 'evidence_ids' => $ids,
            ], [...$part['intent'], 'price_selection' => $part['context']['price_selection'] ?? null]);
            if ($text === null) {
                return null;
            }
            $sections[] = ($part['heading'] ?? app(ChatbotMultipartResponse::class)->heading($part['intent'])).":\n\n".$text;
            $sectionAnswers[$part['id']] = $text;
        }

        return ['text' => implode("\n\n", $sections), 'section_answers' => $sectionAnswers];
    }

    /** @param array<string, string> $evidence
     * @param array<string, mixed> $selection
     * @param array<string, mixed> $intent */
    public function draft(array $evidence, array $selection, array $intent = []): ?string
    {
        $trace = app(ChatbotFailureTrace::class);
        $trace->draftReason = 'grounding_rejected';
        if (count($selection) !== 2 || ! array_key_exists('answer', $selection) || ! array_key_exists('evidence_ids', $selection)
            || ! is_string($selection['answer']) || trim($selection['answer']) === '' || mb_strlen($selection['answer']) > 4000) {
            $trace->draftReason = 'invalid_structure';

            return null;
        }
        $references = $this->render($evidence, ['evidence_ids' => $selection['evidence_ids']]);
        if ($references === null) {
            $ids = $selection['evidence_ids'];
            $trace->draftReason = match (true) {
                ! is_array($ids) || ! array_is_list($ids) => 'invalid_structure',
                $ids === [] || count($ids) > self::MAX_EVIDENCE_IDS => 'invalid_evidence_count',
                array_all($ids, fn (mixed $id): bool => is_string($id)) && count(array_unique($ids)) !== count($ids) => 'duplicate_evidence',
                default => 'unknown_evidence',
            };

            return null;
        }
        foreach ($intent['required_product_ids'] ?? [] as $productId) {
            if (! in_array('product:'.$productId, $selection['evidence_ids'], true)) {
                $trace->draftReason = 'missing_product_evidence';

                return null;
            }
        }
        $answer = trim($selection['answer']);
        if (! $this->validPriceSelection($answer, $evidence, $selection['evidence_ids'], $intent['price_selection'] ?? null)) {
            Log::notice('Chatbot ranking validation rejected.', ['status' => 'order_or_price_claim_mismatch']);
            $trace->draftReason = 'price_scope_mismatch';

            return null;
        }
        if (preg_match('/\b(?:complete|ready[- ]to[- ]use|fully assembled)\b/iu', $answer) === 1) {
            foreach ($selection['evidence_ids'] as $id) {
                if (is_string($id) && preg_match('/\b(?:barebones?|incomplete system configuration)\b/iu', $evidence[$id] ?? '') === 1) {
                    return null;
                }
            }
        }
        if (preg_match('~<[^>]+>|https?://~iu', $answer)
            || (! isset($evidence['compatibility:summary']) && preg_match('/\b(?:compatible|compatibility confirmed|will fit|will work|fully supported)\b/iu', $answer))) {
            return null;
        }
        if (isset($evidence['compatibility:summary'])) {
            if (! in_array('compatibility:summary', $selection['evidence_ids'], true)) {
                return null;
            }
            foreach (['incompatible', 'unknown', 'warning'] as $status) {
                if (str_contains($evidence['compatibility:summary'], '"'.$status.'"') && ! str_contains($answer, '['.$status.']')) {
                    return null;
                }
            }
            if (preg_match('/\b(?:fully compatible|guaranteed|complete compatible|will definitely work)\b/iu', $answer)) {
                return null;
            }
        }
        preg_match_all('/\d+(?:[,.]\d+)*/u', $references, $facts);
        preg_match_all('/\d+(?:[,.]\d+)*/u', $answer, $claims);
        if (($intent['presentation'] ?? null) === 'catalog_cards' && $claims[0] !== []) {
            $trace->draftReason = 'catalog_opening_contains_number';

            return null;
        }
        $numbers = array_map(fn (string $number): string => (string) (float) str_replace(',', '', $number), $facts[0]);
        if (is_numeric($intent['maximum_php'] ?? null)) {
            $numbers[] = (string) (float) $intent['maximum_php'];
        }
        if (is_numeric($intent['minimum_php'] ?? null)) {
            $numbers[] = (string) (float) $intent['minimum_php'];
        }
        if (is_numeric($intent['price_comparison']['difference_php'] ?? null)) {
            $numbers[] = (string) (float) $intent['price_comparison']['difference_php'];
        }
        foreach ($claims[0] as $claim) {
            if (! in_array((string) (float) str_replace(',', '', $claim), $numbers, true)) {
                $trace->draftReason = 'unsupported_number';

                return null;
            }
        }
        foreach ($selection['evidence_ids'] as $id) {
            if (preg_match('/^(.+?) — PHP ([\d,.]+)/u', $evidence[$id], $fact) !== 1) {
                continue;
            }
            $pattern = '/'.preg_quote($fact[1], '/').'\s*(?:is|costs|:|—|ay|kay|amo|nagkantidad)?\s*(?:PHP|₱)\s*([\d,.]+)/iu';
            if (preg_match($pattern, $answer, $assertion) === 1
                && (float) str_replace(',', '', $assertion[1]) !== (float) str_replace(',', '', $fact[2])) {
                return null;
            }
        }
        $productFacts = [];
        foreach ($selection['evidence_ids'] as $id) {
            if (str_starts_with($id, 'product:') && preg_match('/^(.+?) — PHP ([\d,.]+)/u', $evidence[$id], $fact) === 1) {
                $productFacts[$fact[1]] = (float) str_replace(',', '', $fact[2]);
            }
        }
        foreach (preg_split('/\n+|(?<=[.!?])\s+(?=[\p{L}])/u', $answer) ?: [] as $sentence) {
            $named = array_filter(array_keys($productFacts), fn (string $name): bool => mb_stripos($sentence, $name) !== false);
            if (count($named) !== 1 || preg_match('/\b(?:difference|cheaper by|more expensive by|budget|under|below)\b/iu', $sentence)) {
                continue;
            }
            preg_match_all('/(?:PHP|₱)\s*([\d,]+(?:\.\d{1,2})?)/iu', $sentence, $amounts);
            foreach ($amounts[1] as $amount) {
                if ((float) str_replace(',', '', $amount) !== $productFacts[array_values($named)[0]]) {
                    return null;
                }
            }
        }
        if (str_contains($references, 'Demo item only') && ! preg_match('/\b(?:demo|sample)\b/iu', $answer)) {
            return null;
        }

        $trace->draftReason = null;

        if (isset($evidence['selection:no_match_message'])) {
            $priceChoice = app(ChatbotLocalizedResponse::class)->text('Any price', $intent['language'] ?? 'en');
            $answer = preg_replace_callback(
                '/(["\x{27}\x{2018}\x{201C}`])any\h+price(["\x{27}\x{2019}\x{201D}`])/iu',
                fn (array $match): string => $match[1].$priceChoice.$match[2],
                $answer,
            ) ?? $answer;
        }

        return $this->spaceProductEntries($answer, $productFacts);
    }

    /** @param array<string, float> $products */
    private function spaceProductEntries(string $answer, array $products): string
    {
        if ($products !== []) {
            $names = implode('|', array_map(fn (string $name): string => preg_quote($name, '/'), array_keys($products)));
            $answer = preg_replace('/(?<=\S)[\t ]+(?=(?:[-*•]|\d+[.)])[\t ]+(?:\*\*)?(?:'.$names.'))/iu', "\n\n", $answer) ?? $answer;
        }
        $lines = preg_split('/\R/u', $answer) ?: [];
        $formatted = [];
        $previous = null;
        foreach ($lines as $line) {
            $named = array_values(array_filter(array_keys($products), fn (string $name): bool => mb_stripos($line, $name) !== false));
            if (count($named) === 1) {
                if ($previous !== null && $previous !== $named[0] && trim(end($formatted) ?: '') !== '') {
                    $formatted[] = '';
                }
                $previous = $named[0];
            }
            $formatted[] = $line;
        }

        return implode("\n", $formatted);
    }

    /** @param array<string, string> $evidence
     * @param list<string> $references
     * @param array<string, mixed>|null $selection */
    private function validPriceSelection(string $answer, array $evidence, array $references, ?array $selection): bool
    {
        $superlatives = '/\b(?:cheapest|least expensive|lowest[- ]priced|most expensive|highest[- ]priced|pinakamura|pinakabarato|pinakabaratu|pinakamahal)\b/iu';
        if ($selection === null) {
            return true;
        }
        $names = $selection['names'] ?? [];
        $seen = [];
        foreach ($selection['ordered_ids'] as $position => $id) {
            $offset = isset($names[$id]) ? mb_stripos($answer, $names[$id]) : false;
            if ($offset !== false) {
                $seen[$position] = $offset;
            }
        }
        $offsets = array_values($seen);
        $ordered = $offsets;
        sort($ordered);
        if ($offsets !== $ordered) {
            return false;
        }
        if (preg_match($superlatives, $answer) !== 1) {
            return true;
        }
        if (($selection['sort'] ?? null) === null && $selection['scope'] !== 'selected_products') {
            return false;
        }
        $prices = array_intersect_key($selection['prices'], array_flip($selection['comparison_ids'] ?? $selection['ordered_ids']));
        foreach (preg_split('/\n+|(?<=[.!?])\s+(?=[\p{L}])/u', $answer) ?: [] as $sentence) {
            if (preg_match($superlatives, $sentence) !== 1) {
                continue;
            }
            $expensive = preg_match('/\b(?:most expensive|highest[- ]priced|pinakamahal)\b/iu', $sentence) === 1;
            if ($selection['scope'] !== 'selected_products' && $selection['sort'] !== ($expensive ? 'desc' : 'asc')) {
                return false;
            }
            $named = array_keys(array_filter($names, fn (string $name): bool => mb_stripos($sentence, $name) !== false));
            if (count($named) !== 1 || ! isset($prices[$named[0]]) || ! in_array('product:'.$named[0], $references, true)) {
                return false;
            }
            foreach ($prices as $price) {
                $comparison = bccomp($prices[$named[0]], $price, 2);
                if (($expensive && $comparison < 0) || (! $expensive && $comparison > 0)) {
                    return false;
                }
            }
            if ($selection['scope'] === 'selected_products' && preg_match('/\b(?:entire catalog|whole catalog|in the catalog|in the store)\b/iu', $sentence)) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $context
     * @return array<string, string>
     */
    public function evidence(array $context): array
    {
        $evidence = [];
        if (is_array($context['compatibility'] ?? null)) {
            $evidence['compatibility:summary'] = 'Authoritative PHP CompatibilityEngine result for identified parts only; never a complete-build or installation guarantee: '.json_encode($context['compatibility'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }
        foreach (array_slice($context['products'] ?? [], 0, 6) as $index => $product) {
            $price = $product['discount_price'] ?? $product['price'] ?? null;
            if (! is_string($product['name'] ?? null) || ! is_numeric($price)) {
                continue;
            }
            $status = match ($product['inventory']['status'] ?? null) {
                'in_stock' => 'In stock at Sagay',
                'low_stock' => 'Low stock at Sagay',
                'out_of_stock' => 'Out of stock at Sagay',
                default => 'Stock is unconfirmed',
            };
            $text = $product['name'].' — PHP '.number_format((float) $price, 2).'. '.$status.'.';
            if (is_int($product['inventory']['quantity'] ?? null) && $product['inventory']['quantity'] >= 0) {
                $text .= ' Available quantity: '.$product['inventory']['quantity'].'.';
            }
            if ($product['is_demo'] ?? false) {
                $text .= ' Demo item only; listed prices are samples and Battlefront stock is unconfirmed.';
            }
            $evidence['product:'.($product['id'] ?? $index)] = $text;
        }

        return $evidence;
    }

    /** @param array<string, string> $evidence
     * @param  array<string, mixed>  $selection
     */
    public function render(array $evidence, array $selection): ?string
    {
        if (array_keys($selection) !== ['evidence_ids'] || ! is_array($selection['evidence_ids'])
            || ! array_is_list($selection['evidence_ids']) || $selection['evidence_ids'] === []
            || count($selection['evidence_ids']) > self::MAX_EVIDENCE_IDS) {
            return null;
        }
        $ids = $selection['evidence_ids'];
        foreach ($ids as $id) {
            if (! is_string($id) || ! array_key_exists($id, $evidence)) {
                return null;
            }
        }
        if (count(array_unique($ids)) !== count($ids)) {
            return null;
        }

        return implode("\n\n", array_map(fn (string $id): string => $evidence[$id], $ids));
    }
}
