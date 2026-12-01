<?php

namespace App\Console\Commands;

use App\Actions\Chatbot\ClassifyChatbotInquiry;
use App\Actions\Chatbot\Context\ResolveProductContext;
use App\Models\Product;
use App\Repositories\Catalog\ProductCatalogRepository;
use App\Services\Chatbot\ChatbotLanguage;
use App\Services\Chatbot\ChatbotPriceIntent;
use App\Services\Chatbot\PublicChatbotQuery;
use App\Services\Chatbot\Retrieval\CatalogDocumentBuilder;
use App\Services\Chatbot\Retrieval\EmbeddingBudgetExhausted;
use App\Services\Chatbot\Retrieval\GeminiEmbeddingClient;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use InvalidArgumentException;
use JsonException;
use RuntimeException;

#[Signature('chatbot:compare-catalog-documents {--dataset= : Frozen product IDs and synthetic queries} {--prepare-reviews : Export an unlabeled public relevance review packet offline} {--capture-sql : Capture SQL rankings for the frozen cases offline} {--live : Explicitly allow Gemini embedding requests} {--max-embeddings=24 : Maximum planned embedding requests including cache hits}')]
#[Description('Compare catalog embedding document formats in memory against the same frozen MySQL product pool')]
class CompareCatalogEmbeddingDocuments extends Command
{
    public function handle(CatalogDocumentBuilder $documents, GeminiEmbeddingClient $embeddings, ChatbotPriceIntent $prices): int
    {
        try {
            $prepareReviews = (bool) $this->option('prepare-reviews');
            $captureSql = (bool) $this->option('capture-sql');
            if (($prepareReviews && $captureSql) || (($prepareReviews || $captureSql) && $this->option('live'))) {
                throw new InvalidArgumentException('Choose only one of --prepare-reviews, --capture-sql, and --live.');
            }
            [$dataset, $cases] = $this->dataset($prices);
            $model = (string) config('ai_integration.embedding.model');
            $catalog = $this->catalog($dataset['product_ids'], $documents, $model);
            $semanticCases = array_filter($cases, fn (array $case): bool => $case['scenario'] !== 'exact');
            $planned = $semanticCases === [] ? 0 : count($catalog) * 2 + count($semanticCases);
            $limit = filter_var($this->option('max-embeddings'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 350]]);
            if ($limit === false || ($this->option('live') && $planned > $limit)) {
                throw new InvalidArgumentException('The comparison exceeds its embedding budget.');
            }
            if ($catalog === [] || array_any($cases, fn (array $case): bool => array_diff($case['relevant_product_ids'], array_keys($catalog)) !== [])) {
                throw new InvalidArgumentException('All relevant product IDs must be customer-visible members of the frozen pool.');
            }
            foreach ($cases as $case) {
                foreach ($case['relevant_product_ids'] as $id) {
                    $record = $catalog[$id];
                    if (($case['scenario'] !== 'exact' && $record['stock'] <= 0)
                        || (isset($case['category_id']) && $case['category_id'] !== $record['category_id'])
                        || ! $prices->matches($case['price'], $record)) {
                        throw new InvalidArgumentException('A relevance label violates the case stock, category, or price constraints.');
                    }
                }
            }
            $fingerprint = $this->fingerprint($catalog);
            if ($prepareReviews || $captureSql) {
                $packet = $this->reviewPacket($dataset['catalog_version'], $fingerprint, $cases, $catalog, $prices);
                if ($captureSql) {
                    $packet = $this->sqlSnapshot($packet, $cases);
                    if (! hash_equals($fingerprint, $this->fingerprint($this->catalog($dataset['product_ids'], $documents, $model)))) {
                        throw new InvalidArgumentException('The frozen catalog changed during SQL capture. Retry with a stable catalog.');
                    }
                }
                $this->line(json_encode($packet, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

                return self::SUCCESS;
            }
            $report = [
                'mode' => $this->option('live') ? 'live_embeddings' : 'dry_run',
                'catalog_version' => $dataset['catalog_version'], 'catalog_fingerprint' => $fingerprint,
                'dataset_hash' => hash('sha256', json_encode($dataset, JSON_THROW_ON_ERROR)),
                'embedding_model' => $model, 'dimensions' => (int) config('ai_integration.embedding.dimensions'),
                'ranking' => 'exhaustive_cosine_local',
                'requested_products' => count($dataset['product_ids']), 'visible_products' => count($catalog),
                'cases' => count($cases), 'planned_embeddings' => $planned,
                'reviewed_held_out_cases' => count(array_filter($cases, fn (array $case): bool => $case['split'] === 'held_out' && ($case['reviewed'] ?? false))),
            ];
            if (! $this->option('live')) {
                $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

                return self::SUCCESS;
            }

            $vectors = ['baseline' => [], 'product_focused' => []];
            $started = hrtime(true);
            foreach ($semanticCases === [] ? [] : $catalog as $id => $record) {
                foreach (array_keys($vectors) as $format) {
                    $vectors[$format][$id] = $embeddings->embed($record[$format]['text'], document: true, model: $model);
                }
            }
            $report['document_embedding_ms'] = (int) ((hrtime(true) - $started) / 1_000_000);
            $queries = [];
            foreach ($semanticCases as $case) {
                $started = hrtime(true);
                $queries[$case['id']] = ['vector' => $embeddings->embed($case['embedding_query'], model: $model),
                    'duration_ms' => (int) ((hrtime(true) - $started) / 1_000_000)];
            }
            $current = $this->catalog($dataset['product_ids'], $documents, $model);
            $stable = hash_equals($fingerprint, $this->fingerprint($current));
            $results = $this->compare($cases, $catalog, $current, $vectors, $queries, $prices);
            $report += ['catalog_stable' => $stable, 'results' => $results, 'summary' => $this->summarize($results)];
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));

            return $stable ? self::SUCCESS : self::FAILURE;
        } catch (InvalidArgumentException $exception) {
            $this->error($exception->getMessage());
        } catch (EmbeddingBudgetExhausted $exception) {
            $this->error('Embedding budget exhausted. Retry after '.$exception->retryAfter.' seconds.');
        } catch (JsonException|RuntimeException) {
            $this->error('Catalog comparison failed or the embedding provider was unavailable.');
        }

        return self::FAILURE;
    }

    /** @return array{array<string, mixed>, list<array<string, mixed>>} */
    private function dataset(ChatbotPriceIntent $prices): array
    {
        $path = $this->option('dataset');
        if (! is_string($path) || ! is_file($path) || filesize($path) > 200_000) {
            throw new InvalidArgumentException('Provide a comparison JSON file smaller than 200 KB.');
        }
        $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
        $validator = Validator::make(['data' => $data], [
            'data' => ['required', 'array:catalog_version,product_ids,cases'],
            'data.catalog_version' => ['required', 'string', 'max:100', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'data.product_ids' => ['required', 'array', 'list', 'max:75'],
            'data.product_ids.*' => ['required', 'integer:strict', 'distinct:strict', 'min:1'],
            'data.cases' => ['required', 'array', 'list', 'max:200'],
            'data.cases.*' => ['array:id,query,language,scenario,split,reviewed,category_id,relevant_product_ids'],
            'data.cases.*.id' => ['required', 'string', 'max:100', 'distinct', 'regex:/^[a-zA-Z0-9_.-]+$/D'],
            'data.cases.*.query' => ['required', 'string', 'max:250'],
            'data.cases.*.language' => ['required', Rule::in([...ChatbotLanguage::LANGUAGES, 'mixed'])],
            'data.cases.*.scenario' => ['required', Rule::in(['exact', 'discovery', 'budget', 'no_match'])],
            'data.cases.*.split' => ['required', Rule::in(['development', 'held_out'])],
            'data.cases.*.reviewed' => ['sometimes', 'boolean:strict'],
            'data.cases.*.category_id' => ['sometimes', 'integer:strict', 'min:1'],
            'data.cases.*.relevant_product_ids' => ['present', 'array', 'list', 'max:75'],
            'data.cases.*.relevant_product_ids.*' => ['integer:strict', 'min:1'],
        ]);
        if ($validator->fails()) {
            throw new InvalidArgumentException('Invalid catalog comparison dataset.');
        }
        $cases = [];
        $boundary = app(ClassifyChatbotInquiry::class);
        $language = app(ChatbotLanguage::class);
        $unlabeled = $this->option('prepare-reviews') || $this->option('capture-sql');
        foreach ($data['cases'] as $case) {
            if ($boundary->containsSensitiveInput($case['query']) || $boundary->isPrivateSupport($case['query'])
                || preg_match('/\b(?:my order|refund|password|address|phone|token|api key)\b/iu', $case['query'])) {
                throw new InvalidArgumentException('Comparison questions must be synthetic public catalog queries.');
            }
            $relevant = $case['relevant_product_ids'];
            if ($unlabeled && ($relevant !== [] || ($case['reviewed'] ?? false))) {
                throw new InvalidArgumentException('Provide unlabeled cases for review preparation or SQL capture.');
            }
            if ((! $unlabeled && ($relevant === []) !== ($case['scenario'] === 'no_match'))
                || count($relevant) !== count(array_unique($relevant))) {
                throw new InvalidArgumentException('Relevance labels must be unique and empty only for no-match cases.');
            }
            $price = $prices->resolve($language->canonical($case['query']));
            $embeddingQuery = app(PublicChatbotQuery::class)->minimize($price['query']);
            if ($price['error'] !== null || ($case['scenario'] === 'budget' && ! $price['has_minimum'] && ! $price['has_maximum'])
                || ($case['scenario'] !== 'exact' && $embeddingQuery === '')) {
                throw new InvalidArgumentException('Each semantic case needs a recognized public catalog query and valid price bounds.');
            }
            $cases[] = [...$case, 'price' => $price, 'embedding_query' => $embeddingQuery];
        }

        return [$data, $cases];
    }

    /** @param list<int> $ids
     * @return array<int, array<string, mixed>> */
    private function catalog(array $ids, CatalogDocumentBuilder $documents, string $model): array
    {
        $catalog = [];
        foreach (Product::query()->customerEligible()->whereKey($ids)->with(['category', 'tags', 'componentProfile.currentApprovedRevision', 'inventory'])->orderBy('id')->get() as $product) {
            $catalog[$product->id] = [
                'baseline' => $documents->build($product, $model),
                'product_focused' => $documents->build($product, $model, productFocused: true),
                'stock' => $product->inventory->quantity ?? 0,
                'category_id' => $product->category_id,
                'price' => (string) $product->price,
                'discount_price' => $product->discount_price === null ? null : (string) $product->discount_price,
            ];
        }

        return $catalog;
    }

    /** @param array<int, array<string, mixed>> $catalog */
    private function fingerprint(array $catalog): string
    {
        return hash('sha256', json_encode($catalog, JSON_THROW_ON_ERROR));
    }

    /** @param list<array<string, mixed>> $cases
     * @param array<int, array<string, mixed>> $catalog
     * @return array<string, mixed> */
    private function reviewPacket(string $catalogVersion, string $fingerprint, array $cases, array $catalog, ChatbotPriceIntent $prices): array
    {
        $items = [];
        foreach ($catalog as $id => $record) {
            $items[$id] = [
                'product_id' => $id,
                ...array_intersect_key($record['baseline'], array_flip(['product_code', 'name', 'brand', 'category', 'tags', 'specifications'])),
                'selling_price_php' => $record['discount_price'] ?? $record['price'],
                'available' => $record['stock'] > 0,
            ];
        }
        $rows = [];
        foreach ($cases as $case) {
            $eligible = array_filter($catalog, fn (array $record): bool => ($case['scenario'] === 'exact' || $record['stock'] > 0)
                && (! isset($case['category_id']) || $case['category_id'] === $record['category_id'])
                && $prices->matches($case['price'], $record));
            $row = [
                'id' => $case['id'], 'query' => $case['query'], 'language' => $case['language'],
                'scenario' => $case['scenario'], 'split' => $case['split'],
                'eligible_product_ids' => array_keys($eligible),
            ];
            $rows[] = [
                ...$row, 'label_sha256' => hash('sha256', json_encode([$fingerprint, $row], JSON_THROW_ON_ERROR)),
                'reviewer_id' => null, 'reviewed' => false, 'relevance_grades' => null,
            ];
        }

        return [
            'mode' => 'offline_relevance_review',
            'catalog_version' => $catalogVersion,
            'catalog_fingerprint' => $fingerprint,
            'rubric' => ['0' => 'irrelevant', '1' => 'related', '2' => 'useful match', '3' => 'fully satisfies the query'],
            'products' => array_values($items),
            'cases' => $rows,
        ];
    }

    /** @param array<string, mixed> $packet
     * @param list<array<string, mixed>> $cases
     * @return array<string, mixed> */
    private function sqlSnapshot(array $packet, array $cases): array
    {
        $catalog = app(ProductCatalogRepository::class);
        $products = app(ResolveProductContext::class);
        $rows = [];
        foreach ($cases as $index => $case) {
            $review = $packet['cases'][$index];
            $eligible = $review['eligible_product_ids'];
            $ids = match (true) {
                $eligible === [] => [],
                $case['scenario'] === 'exact' => $products->namedProducts($case['query'])->modelKeys(),
                default => $catalog->chatbotCandidates($case['price']['query'], $case['price'], $eligible, useProvider: false)->modelKeys(),
            };
            $rows[] = [
                'id' => $review['id'], 'label_sha256' => $review['label_sha256'],
                'sql' => array_values(array_intersect($ids, $eligible)),
            ];
        }

        return [
            'catalog_version' => $packet['catalog_version'],
            'catalog_fingerprint' => $packet['catalog_fingerprint'],
            'cases' => $rows,
        ];
    }

    /** @param list<array<string, mixed>> $cases
     * @param array<int, array<string, mixed>> $catalog
     * @param array<int, array<string, mixed>> $current
     * @param array<string, array<int, list<float>>> $vectors
     * @param array<string, array{vector: list<float>, duration_ms: int}> $queries
     * @return list<array<string, mixed>> */
    private function compare(array $cases, array $catalog, array $current, array $vectors, array $queries, ChatbotPriceIntent $prices): array
    {
        $results = [];
        foreach ($cases as $case) {
            $result = array_intersect_key($case, array_flip(['id', 'language', 'scenario', 'split', 'reviewed', 'relevant_product_ids']));
            if ($case['scenario'] === 'exact') {
                $ids = app(ResolveProductContext::class)->namedProducts($case['query'])->modelKeys();
                $result['exact_sql'] = array_values(array_intersect($ids, array_keys($current)));
                $result['exact_hit_at_1'] = in_array($result['exact_sql'][0] ?? null, $case['relevant_product_ids'], true);
                $results[] = $result;

                continue;
            }
            $query = $queries[$case['id']];
            $result['query_embedding_ms'] = $query['duration_ms'];
            foreach ($vectors as $format => $documents) {
                $started = hrtime(true);
                $scores = [];
                foreach ($documents as $id => $document) {
                    $score = 0.0;
                    foreach ($query['vector'] as $index => $coordinate) {
                        $score += $coordinate * $document[$index];
                    }
                    $scores[$id] = $score;
                }
                uksort($scores, fn (int $left, int $right): int => ($scores[$right] <=> $scores[$left]) ?: ($left <=> $right));
                foreach ([20, 40] as $depth) {
                    $candidates = array_slice(array_keys($scores), 0, $depth);
                    $currentIds = array_values(array_intersect($candidates, array_keys($current)));
                    $fresh = array_values(array_filter($currentIds, fn (int $id): bool => $catalog[$id][$format]['hash'] === $current[$id][$format]['hash']));
                    $inStock = array_values(array_filter($fresh, fn (int $id): bool => $current[$id]['stock'] > 0));
                    $inCategory = array_values(array_filter($inStock, fn (int $id): bool => ! isset($case['category_id']) || $current[$id]['category_id'] === $case['category_id']));
                    $inBudget = array_values(array_filter($inCategory, fn (int $id): bool => $prices->matches($case['price'], $current[$id])));
                    $top = array_slice($inBudget, 0, 10);
                    $relevant = $case['relevant_product_ids'];
                    $result['rankings'][$format][$depth] = [
                        'raw' => $candidates, 'visible' => $currentIds, 'fresh' => $fresh, 'in_stock' => $inStock,
                        'in_category' => $inCategory, 'within_budget' => $inBudget, 'top_ids' => $top,
                        'recall_at_10' => $relevant === [] ? null : count(array_intersect($top, $relevant)) / count($relevant),
                        'precision_at_5' => $relevant === [] ? null : count(array_intersect(array_slice($top, 0, 5), $relevant)) / 5,
                        'false_positive' => $relevant === [] && $top !== [],
                    ];
                }
                $result['ranking_ms'][$format] = (int) ((hrtime(true) - $started) / 1_000_000);
            }
            foreach ([20, 40] as $depth) {
                $before = array_intersect($result['rankings']['baseline'][$depth]['top_ids'], $case['relevant_product_ids']);
                $after = array_intersect($result['rankings']['product_focused'][$depth]['top_ids'], $case['relevant_product_ids']);
                $result['relevant_changes'][$depth] = ['gained_ids' => array_values(array_diff($after, $before)), 'lost_ids' => array_values(array_diff($before, $after))];
            }
            $results[] = $result;
        }

        return $results;
    }

    /** @param list<array<string, mixed>> $results
     * @return array<string, mixed> */
    private function summarize(array $results): array
    {
        $groups = [];
        foreach ($results as $result) {
            $cohorts = ['all', 'language:'.$result['language'], 'scenario:'.$result['scenario']];
            if ($result['split'] === 'held_out' && ($result['reviewed'] ?? false)) {
                array_push($cohorts, 'reviewed_held_out', 'reviewed_held_out:'.$result['scenario']);
            }
            foreach ($cohorts as $cohort) {
                $groups[$cohort] ??= ['exact_hits' => [], 'scores' => []];
                if (isset($result['exact_hit_at_1'])) {
                    $groups[$cohort]['exact_hits'][] = (int) $result['exact_hit_at_1'];

                    continue;
                }
                foreach ($result['rankings'] as $format => $depths) {
                    foreach ($depths as $depth => $ranking) {
                        $groups[$cohort]['scores'][$format][$depth][] = $ranking;
                    }
                }
            }
        }
        $summary = [];
        foreach ($groups as $cohort => $group) {
            $scores = [];
            foreach ($group['scores'] as $format => $depths) {
                foreach ($depths as $depth => $rankings) {
                    $positives = array_filter($rankings, fn (array $row): bool => $row['recall_at_10'] !== null);
                    $scores[$format][$depth] = [
                        'answerable_cases' => count($positives), 'no_match_cases' => count($rankings) - count($positives),
                        'recall_at_10' => $positives === [] ? null : array_sum(array_column($positives, 'recall_at_10')) / count($positives),
                        'precision_at_5' => $positives === [] ? null : array_sum(array_column($positives, 'precision_at_5')) / count($positives),
                        'false_positive_cases' => count(array_filter($rankings, fn (array $row): bool => $row['false_positive'])),
                    ];
                }
            }
            $exact = $group['exact_hits'];
            $summary[$cohort] = [
                ...($scores === [] ? [] : ['scores' => $scores]),
                'exact_cases' => count($exact),
                'exact_hit_at_1' => $exact === [] ? null : array_sum($exact) / count($exact),
            ];
        }

        return $summary;
    }
}
