<?php

use App\Models\Category;
use App\Models\Product;
use App\Services\Chatbot\Retrieval\CatalogDocumentBuilder;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;

test('the experimental document leads with public product facts while the default hash stays stable', function () {
    $product = Product::factory()->for(Category::factory()->state(['name' => 'Peripherals']))->create([
        'name' => 'Atlas Keyboard', 'product_code' => 'ATLAS-K1', 'brand' => 'Atlas',
        'description' => '<p>'.str_repeat('hilá ', 200).'</p>',
    ]);
    $builder = app(CatalogDocumentBuilder::class);

    $baseline = $builder->build($product);
    $focused = $builder->build($product, productFocused: true);

    expect($focused['text'])->toStartWith("Product: Atlas Keyboard\nModel or SKU: ATLAS-K1\nCategory: Peripherals\nBrand: Atlas")
        ->not->toContain('embedding_model', 'schema_version', '<p>');
    expect($focused['truncated'])->toBeTrue();
    expect(mb_check_encoding($focused['text'], 'UTF-8'))->toBeTrue();
    expect($focused['hash'])->not->toBe($baseline['hash']);
    expect($builder->build($product)['hash'])->toBe($baseline['hash']);
});

test('paired ranking reports deeper recovery and filters stock category and strict budget before scoring', function () {
    config(['ai_integration.qdrant.enabled' => true, 'ai_integration.embedding.requests_per_minute' => 1000,
        'ai_integration.embedding.requests_per_day' => 1000, 'ai_integration.embedding.tokens_per_minute' => 1_000_000]);
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $other = Category::factory()->create(['name' => 'Monitor']);
    $wrongCategory = Product::factory()->available()->for($other)->create(['name' => 'Monitor distractor', 'price' => '400.00']);
    $outOfStock = Product::factory()->for($peripherals)->create(['name' => 'Unavailable Keyboard', 'price' => '400.00']);
    $expensive = Product::factory()->available()->for($peripherals)->count(35)->create(['price' => '500.00', 'discount_price' => null]);
    $match = Product::factory()->available()->for($peripherals)->create(['name' => 'Atlas Keyboard', 'price' => '650.00', 'discount_price' => '450.00']);
    $ids = [$wrongCategory->id, $outOfStock->id, ...$expensive->modelKeys(), $match->id];
    Http::swap(new Factory);
    Http::fake(['https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent' => function (Request $request) {
        $text = $request['content']['parts'][0]['text'];
        $first = match (true) {
            $request['taskType'] === 'RETRIEVAL_QUERY', str_starts_with($text, 'Product: Atlas Keyboard') => 1.0,
            str_contains($text, 'Atlas Keyboard') => 0.0,
            default => 0.5,
        };

        return Http::response(['embedding' => ['values' => [$first, 1.0 - $first, ...array_fill(0, 766, 0.0)]]]);
    }])->preventStrayRequests();
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('comparison.json', json_encode(['catalog_version' => 'fixture-v1', 'product_ids' => $ids, 'cases' => [
        ['id' => 'budget', 'query' => 'quiet keyboard under PHP 500.', 'language' => 'en', 'scenario' => 'budget',
            'split' => 'held_out', 'reviewed' => true, 'category_id' => $peripherals->id, 'relevant_product_ids' => [$match->id]],
        ['id' => 'exact', 'query' => 'Atlas Keyboard', 'language' => 'en', 'scenario' => 'exact',
            'split' => 'held_out', 'reviewed' => true, 'relevant_product_ids' => [$match->id]],
    ]], JSON_THROW_ON_ERROR));

    $exit = Artisan::call('chatbot:compare-catalog-documents', [
        '--dataset' => $disk->path('comparison.json'), '--live' => true, '--max-embeddings' => 80,
    ]);

    $output = Artisan::output();
    expect($exit)->toBe(0, $output);
    $report = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    $result = $report['results'][0];
    expect($report['catalog_stable'])->toBeTrue();
    expect($result['rankings']['baseline'][20]['raw'])->toHaveCount(20);
    expect($result['rankings']['baseline'][40]['raw'])->toHaveCount(38);
    expect($result['rankings']['baseline'][40]['in_stock'])->not->toContain($outOfStock->id);
    expect($result['rankings']['baseline'][40]['in_category'])->not->toContain($wrongCategory->id);
    expect($result['rankings']['baseline'][40]['within_budget'])->toBe([$match->id]);
    expect($result['relevant_changes'][20]['gained_ids'])->toBe([$match->id]);
    expect($result['relevant_changes'][40]['gained_ids'])->toBe([]);
    expect($report['summary']['reviewed_held_out']['scores']['product_focused'][20]['recall_at_10'])->toBe(1);
    expect($report['results'][1]['exact_sql'])->toBe([$match->id]);
    expect($report['summary']['reviewed_held_out']['exact_hit_at_1'])->toBe(1);
    Http::assertSentCount(77);
});

test('dry runs and rejected live budgets do not call the provider', function () {
    $product = Product::factory()->available()->create();
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('comparison.json', json_encode(['catalog_version' => 'fixture-v1', 'product_ids' => [$product->id], 'cases' => [
        ['id' => 'keyboard', 'query' => 'keyboard', 'language' => 'en', 'scenario' => 'discovery',
            'split' => 'development', 'relevant_product_ids' => [$product->id]],
    ]], JSON_THROW_ON_ERROR));
    $args = ['--dataset' => $disk->path('comparison.json')];

    expect(Artisan::call('chatbot:compare-catalog-documents', $args))->toBe(0);
    $dry = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($dry)->toMatchArray(['mode' => 'dry_run', 'planned_embeddings' => 3, 'reviewed_held_out_cases' => 0]);
    expect(Artisan::call('chatbot:compare-catalog-documents', [...$args, '--live' => true, '--max-embeddings' => 2]))->toBe(1);
    Http::assertNothingSent();
});

test('relevance review exports only public facts with blank labels and scenario eligibility', function () {
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $product = Product::factory()->available()->for($peripherals)->create(['name' => 'Atlas Keyboard', 'price' => '600.00', 'discount_price' => '400.00']);
    $unavailable = Product::factory()->for($peripherals)->create(['name' => 'Orion Keyboard', 'price' => '400.00', 'discount_price' => null]);
    $inactive = Product::factory()->available()->for($peripherals)->create(['name' => 'Nova Keyboard', 'is_active' => false]);
    $disk = $this->fakeIsolatedStorage('local');
    $case = ['language' => 'en', 'split' => 'development', 'relevant_product_ids' => []];
    $disk->put('comparison.json', json_encode(['catalog_version' => 'fixture-review',
        'product_ids' => [$product->id, $unavailable->id, $inactive->id], 'cases' => [
            [...$case, 'id' => 'budget', 'query' => 'Keyboard under PHP 500', 'scenario' => 'budget'],
            [...$case, 'id' => 'exact', 'query' => $unavailable->name, 'scenario' => 'exact'],
        ],
    ], JSON_THROW_ON_ERROR));
    $args = ['--dataset' => $disk->path('comparison.json'), '--prepare-reviews' => true];

    expect(Artisan::call('chatbot:compare-catalog-documents', $args))->toBe(0);
    $packet = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($packet['mode'])->toBe('offline_relevance_review')
        ->and(array_column($packet['products'], 'product_id'))->toBe([$product->id, $unavailable->id])
        ->and($packet['products'][0]['selling_price_php'])->toBe('400.00')
        ->and($packet['cases'][0])->toMatchArray(['eligible_product_ids' => [$product->id], 'reviewed' => false, 'relevance_grades' => null])
        ->and($packet['cases'][1]['eligible_product_ids'])->toContain($unavailable->id)
        ->and($packet['cases'][0]['label_sha256'])->toMatch('/^[a-f0-9]{64}$/');
    expect(Artisan::call('chatbot:compare-catalog-documents', [...$args, '--live' => true]))->toBe(1);
    expect(Artisan::call('chatbot:compare-catalog-documents', [...$args, '--capture-sql' => true]))->toBe(1);
    expect(Artisan::call('chatbot:compare-catalog-documents', ['--dataset' => $disk->path('comparison.json'), '--capture-sql' => true]))->toBe(0);
    $snapshot = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($snapshot)->toBe([
        'catalog_version' => $packet['catalog_version'],
        'catalog_fingerprint' => $packet['catalog_fingerprint'],
        'cases' => [
            ['id' => 'budget', 'label_sha256' => $packet['cases'][0]['label_sha256'], 'sql' => [$product->id]],
            ['id' => 'exact', 'label_sha256' => $packet['cases'][1]['label_sha256'], 'sql' => [$unavailable->id]],
        ],
    ]);
    Http::assertNothingSent();
});

test('retrieval scoring imports only completed reviews for the same frozen cases', function () {
    $selected = Product::factory()->available()->for(Category::factory()->state(['name' => 'Peripherals']))->create(['name' => 'Atlas Keyboard']);
    $other = Product::factory()->available()->create(['name' => 'Orion Monitor']);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('cases.json', json_encode(['catalog_version' => 'fixture-review',
        'product_ids' => [$selected->id, $other->id], 'cases' => [[
            'id' => 'reviewed-discovery', 'query' => 'keyboard', 'language' => 'en',
            'scenario' => 'discovery', 'split' => 'development', 'relevant_product_ids' => [],
        ]],
    ], JSON_THROW_ON_ERROR));
    expect(Artisan::call('chatbot:compare-catalog-documents', ['--dataset' => $disk->path('cases.json'), '--prepare-reviews' => true]))->toBe(0);
    $packet = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect(Artisan::call('chatbot:compare-catalog-documents', ['--dataset' => $disk->path('cases.json'), '--capture-sql' => true]))->toBe(0);
    $snapshot = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    $disk->put('snapshot.json', json_encode($snapshot, JSON_THROW_ON_ERROR));
    $disk->put('reviews.json', json_encode($packet, JSON_THROW_ON_ERROR));
    $args = ['--dataset' => $disk->path('snapshot.json'), '--reviews' => $disk->path('reviews.json')];
    expect(Artisan::call('chatbot:evaluate-retrieval', $args))->toBe(1);

    $packet['cases'][0]['reviewed'] = true;
    $packet['cases'][0]['reviewer_id'] = 'fixture-reviewer';
    $packet['cases'][0]['relevance_grades'] = [$selected->id => 3, $other->id => 0];
    $disk->put('reviews.json', json_encode($packet, JSON_THROW_ON_ERROR));
    expect(Artisan::call('chatbot:evaluate-retrieval', $args))->toBe(0);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['reviewed_grades_used'])->toBeTrue()
        ->and($report['rrf_k'])->toBeNull()
        ->and(array_keys($report['summary']))->toBe(['sql'])
        ->and($report['summary']['sql']['ndcg_at_10'])->toBe(1);

    $disk->put('snapshot.json', json_encode([...$snapshot, 'catalog_fingerprint' => str_repeat('f', 64)], JSON_THROW_ON_ERROR));
    expect(Artisan::call('chatbot:evaluate-retrieval', $args))->toBe(1);
    $disk->put('snapshot.json', json_encode($snapshot, JSON_THROW_ON_ERROR));

    $packet['cases'][0]['query'] = 'wireless mouse';
    $disk->put('reviews.json', json_encode($packet, JSON_THROW_ON_ERROR));
    expect(Artisan::call('chatbot:evaluate-retrieval', $args))->toBe(1);
    Http::assertNothingSent();
});

test('catalog drift excludes changed and hidden products and invalidates the paired report', function () {
    config(['ai_integration.qdrant.enabled' => true]);
    $changed = Product::factory()->available()->create();
    $hidden = Product::factory()->available()->create();
    Http::swap(new Factory);
    Http::fake(['https://generativelanguage.googleapis.com/v1beta/models/gemini-embedding-001:embedContent' => function (Request $request) use ($changed, $hidden) {
        if ($request['taskType'] === 'RETRIEVAL_QUERY') {
            $changed->update(['description' => 'Changed after indexing']);
            $hidden->update(['is_active' => false]);
        }

        return Http::response(['embedding' => ['values' => [1, ...array_fill(0, 767, 0)]]]);
    }])->preventStrayRequests();
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('comparison.json', json_encode(['catalog_version' => 'fixture-v1', 'product_ids' => [$changed->id, $hidden->id], 'cases' => [
        ['id' => 'keyboard', 'query' => 'keyboard', 'language' => 'en', 'scenario' => 'discovery',
            'split' => 'development', 'relevant_product_ids' => [$changed->id]],
    ]], JSON_THROW_ON_ERROR));

    expect(Artisan::call('chatbot:compare-catalog-documents', ['--dataset' => $disk->path('comparison.json'), '--live' => true]))->toBe(1);

    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($report['catalog_stable'])->toBeFalse();
    expect($report['results'][0]['rankings']['baseline'][20])->toMatchArray([
        'raw' => [$changed->id, $hidden->id], 'visible' => [$changed->id], 'fresh' => [], 'top_ids' => [],
    ]);
});
