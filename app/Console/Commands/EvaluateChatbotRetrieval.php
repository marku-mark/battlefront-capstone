<?php

namespace App\Console\Commands;

use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;

#[Signature('chatbot:evaluate-retrieval {--dataset= : Public product candidate snapshots as JSON} {--reviews= : Completed relevance review packet for those snapshots}')]
#[Description('Compare retrieval snapshots and RRF offline without contacting providers')]
class EvaluateChatbotRetrieval extends Command
{
    public function handle(): int
    {
        $data = $this->readJson($this->option('dataset'));
        if ($data === null) {
            $this->error('Provide a retrieval dataset file smaller than 2 MB.');

            return self::FAILURE;
        }
        $reviewed = $this->option('reviews') !== null;
        $snapshotHash = $reviewed ? hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)) : null;
        if ($reviewed) {
            $data = $this->attachReviews($data, $this->readJson($this->option('reviews')));
            if ($data === null) {
                $this->error('Use complete reviewed grades bound to the same catalog and case fingerprints.');

                return self::FAILURE;
            }
        }
        $validator = Validator::make(['dataset' => $data], [
            'dataset' => ['required', 'array:catalog_version,catalog_fingerprint,cases'],
            'dataset.catalog_version' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'dataset.catalog_fingerprint' => ['sometimes', 'string', 'regex:/^[a-f0-9]{64}$/D'],
            'dataset.cases' => ['required', 'array', 'list', 'min:1', 'max:1000'],
            'dataset.cases.*' => ['array:id,relevant_product_ids,relevance_grades,sql,algolia,qdrant,expected_no_match,language,scenario'],
            'dataset.cases.*.language' => ['sometimes', Rule::in(['en', 'tl', 'ceb', 'hil', 'mixed'])],
            'dataset.cases.*.scenario' => ['sometimes', Rule::in(['exact', 'discovery', 'budget', 'no_match'])],
            'dataset.cases.*.sql' => ['sometimes', 'array', 'max:100'],
            'dataset.cases.*.sql.*' => ['required', 'integer:strict', 'min:1'],
            'dataset.cases.*.expected_no_match' => ['sometimes', 'boolean'],
            'dataset.cases.*.id' => ['required', 'string', 'max:100', 'distinct', 'regex:/^[a-zA-Z0-9_.-]+$/'],
            'dataset.cases.*.relevant_product_ids' => ['present', 'array', 'max:100'],
            'dataset.cases.*.relevant_product_ids.*' => ['required', 'integer:strict', 'min:1'],
            'dataset.cases.*.relevance_grades' => ['sometimes', 'array', 'max:100'],
            'dataset.cases.*.relevance_grades.*' => ['required', 'integer:strict', 'between:1,3'],
            'dataset.cases.*.algolia' => ['sometimes', 'array', 'max:100'],
            'dataset.cases.*.algolia.*' => ['required', 'integer:strict', 'min:1'],
            'dataset.cases.*.qdrant' => ['sometimes', 'array', 'max:100'],
            'dataset.cases.*.qdrant.*' => ['required', 'integer:strict', 'min:1'],
        ]);
        if ($validator->fails()) {
            $this->error('Invalid retrieval dataset. Supply catalog version, case IDs, relevant IDs and bounded candidate lists only.');

            return self::FAILURE;
        }
        $cases = $data['cases'];
        $candidateFields = ['sql', 'algolia', 'qdrant'];
        $sources = array_values(array_intersect($candidateFields, array_keys($cases[0])));
        if ($sources === []) {
            $this->error('Provide at least one retrieval snapshot source.');

            return self::FAILURE;
        }
        $rrfK = in_array('algolia', $sources, true) && in_array('qdrant', $sources, true) ? 60 : null;
        $cohorts = ['language' => [], 'scenario' => []];
        foreach ($cases as $case) {
            if (array_values(array_intersect($candidateFields, array_keys($case))) !== $sources) {
                $this->error('Provide the same retrieval snapshot sources for every case.');

                return self::FAILURE;
            }
            if (($case['relevant_product_ids'] === []) !== ($case['expected_no_match'] ?? false)) {
                $this->error('Empty relevance labels require expected_no_match=true; positive cases must contain relevant IDs.');

                return self::FAILURE;
            }
            foreach (['relevant_product_ids', ...$sources] as $field) {
                if (! array_is_list($case[$field]) || count(array_unique($case[$field])) !== count($case[$field])) {
                    $this->error('Retrieval IDs must be unique ordered lists.');

                    return self::FAILURE;
                }
            }
            if (isset($case['relevance_grades']) && (count($case['relevance_grades']) !== count($case['relevant_product_ids'])
                || array_diff(array_keys($case['relevance_grades']), $case['relevant_product_ids']) !== [])) {
                $this->error('Relevance grades must map every relevant product ID to an integer from 1 to 3.');

                return self::FAILURE;
            }
            foreach (array_keys($cohorts) as $dimension) {
                if (isset($case[$dimension])) {
                    $cohorts[$dimension][$case[$dimension]][] = $case;
                }
            }
        }
        $report = $this->score($cases, $sources, $rrfK);
        $depthSummary = [];
        foreach ([10, 20, 40] as $depth) {
            $depthSummary[$depth] = $this->score($cases, $sources, $rrfK, $depth)['summary'];
        }
        $cohortSummary = [];
        foreach ($cohorts as $dimension => $groups) {
            foreach ($groups as $label => $group) {
                $summary = $this->score($group, $sources, $rrfK);
                unset($summary['results']);
                $cohortSummary[$dimension][$label] = $summary;
            }
        }
        $this->line(json_encode([
            'mode' => 'offline_snapshot', 'metrics_version' => 4, 'catalog_version' => $data['catalog_version'],
            'catalog_fingerprint' => $data['catalog_fingerprint'] ?? null,
            'reviewed_grades_used' => $reviewed, 'review_snapshot_hash' => $snapshotHash,
            'relevance_grades' => ['minimum' => 1, 'maximum' => 3, 'default_for_relevant_ids' => 1],
            'precision_denominators' => ['precision_at_5' => 5, 'precision_at_10' => 10, 'precision_among_returned' => 'max(1, returned in top 10)'],
            'dataset_hash' => hash('sha256', json_encode($data, JSON_THROW_ON_ERROR)),
            'rrf_k' => $rrfK, ...$report, 'candidate_depths' => $depthSummary, 'cohorts' => $cohortSummary,
            'live_quality_verified' => false,
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));

        return self::SUCCESS;
    }

    /** @return array<string, mixed>|null */
    private function readJson(mixed $path): ?array
    {
        if (! is_string($path) || ! is_file($path) || filesize($path) > 2_000_000) {
            return null;
        }
        try {
            $contents = file_get_contents($path);
            $data = $contents === false ? null : json_decode($contents, true, flags: JSON_THROW_ON_ERROR);

            return is_array($data) ? $data : null;
        } catch (JsonException) {
            return null;
        }
    }

    /** @param array<string, mixed> $data
     * @param array<string, mixed>|null $packet
     * @return array<string, mixed>|null */
    private function attachReviews(array $data, ?array $packet): ?array
    {
        $fingerprint = $data['catalog_fingerprint'] ?? null;
        $reviews = $packet['cases'] ?? null;
        if (($packet['mode'] ?? null) !== 'offline_relevance_review'
            || ! is_string($fingerprint) || preg_match('/^[a-f0-9]{64}$/D', $fingerprint) !== 1
            || $fingerprint !== ($packet['catalog_fingerprint'] ?? null)
            || ($data['catalog_version'] ?? null) !== ($packet['catalog_version'] ?? null)
            || ! is_array($reviews) || ! array_is_list($reviews)
            || ! is_array($cases = $data['cases'] ?? null) || ! array_is_list($cases)) {
            return null;
        }
        $byId = [];
        foreach ($reviews as $review) {
            if (! is_array($review) || ! is_string($id = $review['id'] ?? null) || isset($byId[$id])) {
                return null;
            }
            $byId[$id] = $review;
        }

        foreach ($cases as $index => $case) {
            if (! is_array($case) || ! is_string($case['id'] ?? null)
                || array_intersect_key($case, array_flip(['relevant_product_ids', 'relevance_grades', 'expected_no_match'])) !== []) {
                return null;
            }
            $review = $byId[$case['id']] ?? [];
            $row = array_replace(
                array_fill_keys(['id', 'query', 'language', 'scenario', 'split', 'eligible_product_ids'], null),
                array_intersect_key($review, array_flip(['id', 'query', 'language', 'scenario', 'split', 'eligible_product_ids'])),
            );
            $hash = hash('sha256', json_encode([$fingerprint, $row], JSON_THROW_ON_ERROR));
            $eligible = $review['eligible_product_ids'] ?? null;
            $grades = $review['relevance_grades'] ?? null;
            if (($review['reviewed'] ?? null) !== true || ! is_string($review['reviewer_id'] ?? null)
                || trim($review['reviewer_id']) === '' || $hash !== ($review['label_sha256'] ?? null)
                || $hash !== ($case['label_sha256'] ?? null) || ! is_array($eligible) || ! array_is_list($eligible)
                || ! array_all($eligible, fn (mixed $id): bool => is_int($id) && $id > 0)
                || ! is_array($grades) || count($grades) !== count($eligible)
                || array_diff(array_keys($grades), $eligible) !== []
                || ! array_all($grades, fn (mixed $grade): bool => is_int($grade) && $grade >= 0 && $grade <= 3)) {
                return null;
            }
            $positiveGrades = array_filter($grades, fn (int $grade): bool => $grade > 0);
            unset($case['label_sha256']);
            $cases[$index] = [...$case, 'language' => $review['language'] ?? null, 'scenario' => $review['scenario'] ?? null,
                'relevant_product_ids' => array_keys($positiveGrades), 'relevance_grades' => $positiveGrades,
                'expected_no_match' => $positiveGrades === []];
            unset($byId[$case['id']]);
        }

        return $byId === [] ? [...$data, 'cases' => $cases] : null;
    }

    /** @param list<array<string, mixed>> $cases
     * @param list<string> $sources
     * @return array<string, mixed> */
    private function score(array $cases, array $sources, ?int $rrfK, ?int $depth = null): array
    {
        $positiveCases = count(array_filter($cases, fn (array $case): bool => $case['relevant_product_ids'] !== []));
        $negativeCases = count($cases) - $positiveCases;
        $quality = ['recall_at_10', 'mrr_at_10', 'ndcg_at_10', 'precision_at_10', 'precision_at_5', 'precision_among_returned', 'hit_at_1'];
        $initialTotals = [
            'recall_at_10' => 0.0, 'mrr_at_10' => 0.0, 'ndcg_at_10' => 0.0,
            'precision_at_10' => 0.0, 'precision_at_5' => 0.0, 'precision_among_returned' => 0.0,
            'hit_at_1' => 0.0, 'zero_result_cases' => 0, 'false_positive_cases' => 0,
        ];
        $totals = array_fill_keys($rrfK === null ? $sources : [...$sources, 'rrf'], $initialTotals);
        $results = [];
        foreach ($cases as $case) {
            $grades = $case['relevance_grades'] ?? array_fill_keys($case['relevant_product_ids'], 1);
            $idealGrades = array_values($grades);
            rsort($idealGrades);
            $idealGain = $this->discountedGain(array_slice($idealGrades, 0, 10));
            $rankings = [];
            foreach ($sources as $source) {
                $rankings[$source] = array_slice(array_values($case[$source]), 0, $depth);
            }
            if ($rrfK !== null) {
                $scores = [];
                foreach (['algolia', 'qdrant'] as $source) {
                    foreach ($rankings[$source] as $index => $id) {
                        $scores[$id] = ($scores[$id] ?? 0) + 1 / ($rrfK + $index + 1);
                    }
                }
                uksort($scores, fn (int $a, int $b): int => ($scores[$b] <=> $scores[$a]) ?: ($a <=> $b));
                $rankings['rrf'] = array_keys($scores);
            }
            $metrics = [];
            foreach ($rankings as $source => $ids) {
                $top = array_slice($ids, 0, 10);
                $relevant = count(array_intersect($case['relevant_product_ids'], $top));
                $recall = $case['relevant_product_ids'] !== [] ? $relevant / count($case['relevant_product_ids']) : null;
                $reciprocal = 0.0;
                foreach ($top as $index => $id) {
                    if (in_array($id, $case['relevant_product_ids'], true)) {
                        $reciprocal = 1 / ($index + 1);
                        break;
                    }
                }
                $precision = $recall !== null ? $relevant / 10 : null;
                $precisionAmongReturned = $recall !== null ? $relevant / max(1, count($top)) : null;
                $metrics[$source] = [
                    'recall_at_10' => $recall, 'mrr_at_10' => $reciprocal, 'precision_at_10' => $precision,
                    'ndcg_at_10' => $idealGain > 0 ? $this->discountedGain(array_map(fn (int $id): int => $grades[$id] ?? 0, $top)) / $idealGain : null,
                    'precision_at_5' => $recall !== null ? count(array_intersect($case['relevant_product_ids'], array_slice($top, 0, 5))) / 5 : null,
                    'hit_at_1' => $recall !== null ? (int) in_array($top[0] ?? null, $case['relevant_product_ids'], true) : null,
                    'precision_among_returned' => $precisionAmongReturned, 'top_ids' => $top,
                ];
                foreach ($quality as $metric) {
                    $totals[$source][$metric] = ($totals[$source][$metric] ?? 0.0) + ($metrics[$source][$metric] ?? 0);
                }
                $totals[$source]['zero_result_cases'] = ($totals[$source]['zero_result_cases'] ?? 0) + (int) ($ids === []);
                $totals[$source]['false_positive_cases'] = ($totals[$source]['false_positive_cases'] ?? 0) + (int) ($case['relevant_product_ids'] === [] && $ids !== []);
            }
            $results[] = ['id' => $case['id'], 'metrics' => $metrics];
        }
        $summary = [];
        foreach ($totals as $source => $metrics) {
            foreach ($quality as $metric) {
                $summary[$source][$metric] = $positiveCases > 0 ? ($metrics[$metric] ?? 0.0) / $positiveCases : null;
            }
            $summary[$source]['zero_result_cases'] = $metrics['zero_result_cases'];
            $summary[$source]['false_positive_cases'] = $metrics['false_positive_cases'];
            $summary[$source]['false_positive_rate'] = $negativeCases > 0 ? $metrics['false_positive_cases'] / $negativeCases : null;
            $summary[$source]['zero_result_rate'] = $metrics['zero_result_cases'] / count($results);
        }

        return ['cases' => count($results), 'positive_cases' => $positiveCases, 'negative_cases' => $negativeCases, 'summary' => $summary, 'results' => $results];
    }

    /** @param list<int> $grades */
    private function discountedGain(array $grades): float
    {
        $gain = 0.0;
        foreach ($grades as $rank => $grade) {
            $gain += (2 ** $grade - 1) / log($rank + 2, 2);
        }

        return $gain;
    }
}
