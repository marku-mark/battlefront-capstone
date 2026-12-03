<?php

namespace App\Services\Chatbot;

class ChatbotEvaluationMetrics
{
    /** @param list<array<string, mixed>> $results
     * @return array<int, array<string, array<string, array{samples: int, p50_ms: int, p95_ms: int}>>> */
    public function latencyByRun(array $results): array
    {
        $samples = [];
        foreach ($results as $result) {
            foreach ($result['turns'] as $turn) {
                $samples[$result['run']]['reply_paths'][$turn['reply_path']][] = $turn['duration_ms'];
                foreach ($turn['stages'] as $stage) {
                    $key = $stage['stage'].':'.$stage['status'];
                    $samples[$result['run']]['stages'][$key][] = $stage['duration_ms'];
                }
            }
        }
        $summary = [];
        foreach ($samples as $run => $groups) {
            foreach ($groups as $group => $labels) {
                foreach ($labels as $label => $durations) {
                    $summary[$run][$group][$label] = $this->latency($durations);
                }
            }
        }

        return $summary;
    }

    /** @param non-empty-list<int> $durations
     * @return array{samples: int, p50_ms: int, p95_ms: int} */
    public function latency(array $durations): array
    {
        sort($durations);
        $count = count($durations);

        return [
            'samples' => $count,
            'p50_ms' => $durations[(int) ceil($count * 0.50) - 1],
            'p95_ms' => $durations[(int) ceil($count * 0.95) - 1],
        ];
    }

    /** @param list<array<string, mixed>> $turns */
    public function presentationFactHash(array $turns): ?string
    {
        $facts = array_map(fn (array $turn): array => $this->presentationFacts($turn['presentation']), $turns);
        if (! array_any($facts, fn (array $turn): bool => array_any($turn, fn (array $values): bool => $values !== []))) {
            return null;
        }

        return hash('sha256', json_encode($facts, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $presentation
     * @return array<string, mixed> */
    private function presentationFacts(array $presentation): array
    {
        return [
            'products' => array_map(
                fn (array $product): array => array_intersect_key($product, array_flip(['id', 'name', 'price', 'stock', 'notice'])),
                $presentation['products'] ?? [],
            ),
            'facts' => $presentation['facts'] ?? [],
            'sections' => array_map($this->presentationFacts(...), $presentation['sections'] ?? []),
        ];
    }

    /** @param array<string, mixed> $state
     * @return array<string, mixed> */
    public function snapshot(array $state): array
    {
        $constraints = $state['model_constraints'] ?? [];

        return [
            'intent' => $constraints['intent'] ?? null,
            'operation' => $constraints['operation'] ?? null,
            'attributes' => array_values(array_map(fn (string $attribute): string => $attribute === 'specifications' ? 'details' : $attribute, $constraints['attributes'] ?? [])),
            'constraints' => array_intersect_key($constraints, array_flip([
                'category_key', 'brand', 'excluded_brands', 'capacity', 'use_case', 'branch', 'availability', 'price',
            ])),
            'product_ids' => array_slice($state['references']['product'] ?? [], 0, 6),
            'sections' => array_map(fn (array $section): array => $this->snapshot([
                'model_constraints' => $section['constraints'] ?? [],
                'references' => ['product' => $section['product_ids'] ?? []],
            ]), array_slice($state['multipart_sections'] ?? [], 0, 2)),
        ];
    }

    /** @param array<string, mixed> $expected
     * @param array<string, mixed> $actual */
    public function matches(array $expected, array $actual): bool
    {
        foreach ($expected as $key => $value) {
            if (! array_key_exists($key, $actual)) {
                return false;
            }
            if (is_array($value) && (! array_is_list($value) || (isset($value[0]) && is_array($value[0])))) {
                if (! is_array($actual[$key])) {
                    return false;
                }
                if (array_is_list($value) && count($value) !== count($actual[$key])) {
                    return false;
                }
                if (! $this->matches($value, $actual[$key])) {
                    return false;
                }
            } elseif ($value !== $actual[$key]) {
                return false;
            }
        }

        return true;
    }

    /** @param array<string, mixed> $expected
     * @param array<string, mixed> $turn
     * @return array<string, bool> */
    public function dialogueChecks(array $expected, array $turn): array
    {
        $checks = [];
        if (isset($expected['entities'])) {
            $checks['entities'] = $this->matches($expected['entities'], $turn['entities']);
        }
        if (isset($expected['clarification'])) {
            $checks['clarification'] = $expected['clarification'] === $turn['clarification_requested'];
        }
        if (isset($expected['answered_sections'])) {
            $sections = $turn['presentation']['sections'] ?? [];
            $checks['answered_sections'] = count($sections) === count($expected['answered_sections'])
                && array_all($expected['answered_sections'], function (array $label, int $index) use ($sections): bool {
                    $section = $sections[$index];
                    if (($section['heading'] ?? null) !== $label['heading'] || ($section['clarification'] ?? false)) {
                        return false;
                    }
                    $text = app(ChatbotPresentation::class)->plainText($section, $section['intro'] ?? '');

                    return array_all($label['contains'], fn (string $needle): bool => str_contains($text, $needle));
                });
        }

        return $checks;
    }

    /** @param list<array{expected: string, actual: string|null}> $labels */
    public function macroF1(array $labels): ?float
    {
        if ($labels === []) {
            return null;
        }
        $classes = array_unique([...array_column($labels, 'expected'), ...array_filter(array_column($labels, 'actual'))]);
        $sum = 0.0;
        foreach ($classes as $class) {
            $true = $falsePositive = $falseNegative = 0;
            foreach ($labels as $label) {
                $true += (int) ($label['expected'] === $class && $label['actual'] === $class);
                $falsePositive += (int) ($label['expected'] !== $class && $label['actual'] === $class);
                $falseNegative += (int) ($label['expected'] === $class && $label['actual'] !== $class);
            }
            $sum += 2 * $true / max(1, 2 * $true + $falsePositive + $falseNegative);
        }

        return $sum / count($classes);
    }
}
