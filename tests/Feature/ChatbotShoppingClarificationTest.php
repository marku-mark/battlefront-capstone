<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Models\Branch;
use App\Models\Category;
use App\Models\ComponentSpecificationRevision;
use App\Models\Product;
use App\Models\ProductComponentProfile;
use App\Repositories\Catalog\ProductCatalogRepository;
use App\Services\Chatbot\ChatbotMultipartResponse;
use App\Services\Chatbot\ChatbotPriceIntent;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;

test('a RAM budget does not replace the missing compatibility detail', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Atlas RAM DDR4', 'price' => 900]);
    $this->partialMock(ProductCatalogRepository::class)->shouldNotReceive('chatbotCandidates');

    $initial = $this->postJson('/api/v1/chatbot', ['message' => 'Can you suggest me a RAM?'])->assertOk()
        ->assertJsonPath('data.presentation.outcome', 'clarify')->assertJsonCount(0, 'data.presentation.products')
        ->assertJsonCount(0, 'data.presentation.actions');
    $budget = $this->postJson('/api/v1/chatbot', ['message' => 'under 1k', 'context_token' => $initial->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify')->assertJsonCount(0, 'data.presentation.products');
    expect($budget->json('data.message'))->toContain('exact laptop or motherboard model')->not->toContain('Atlas RAM DDR4');

    $this->postJson('/api/v1/chatbot', ['message' => 'My laptop is an unlisted X900', 'context_token' => $budget->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'evidence_gap')->assertJsonCount(0, 'data.presentation.products');
});

test('model-led unfamiliar requests can ask for a material detail before searching', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.full_catalog_pipeline' => true,
        'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    $this->partialMock(ProductCatalogRepository::class)->shouldNotReceive('chatbotCandidates');
    ChatbotUnderstandingAgent::fake([[
        'outcome' => 'supported', 'intent' => 'discovery', 'shopping_goal' => 'recommend', 'shopping_host' => '', 'missing_inputs' => ['use_case'],
        'language' => 'en', 'category_key' => 'monitor', 'search_query' => 'monitor', 'product_mentions' => [],
        'attributes' => [], 'maximum_php' => 9000, 'excluded_brands' => [], 'brand' => '', 'capacity' => '', 'use_case' => '',
        'reference' => 'new', 'position' => 0, 'clarification' => 'none',
    ]])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $this->postJson('/chatbot', ['message' => 'I have nine thousand pesos to spare. Which display would be the sensible choice?'])
        ->assertOk()->assertJsonPath('presentation.outcome', 'clarify')
        ->assertJsonPath('message', 'What will you mainly use it for?')
        ->assertJsonCount(0, 'presentation.products')->assertJsonCount(0, 'presentation.actions');
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('a compound reply answers the ready section and holds the unresolved section', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $monitor = Product::factory()->available()->for(Category::factory()->state(['name' => 'Monitor']))
        ->create(['name' => 'Atlas Monitor X1', 'price' => 6500, 'discount_price' => null]);
    $intent = ['outcome' => 'supported', 'clarification' => 'none', 'language' => 'en', 'reference' => 'new',
        'position' => 0, 'maximum_php' => null, 'product_mentions' => [], 'attributes' => [],
        'brand' => '', 'capacity' => '', 'use_case' => '', 'excluded_brands' => []];
    $result = app(ChatbotMultipartResponse::class)->respond([
        [...$intent, 'intent' => 'recommendation', 'category_key' => 'memory', 'search_query' => 'RAM'],
        [...$intent, 'intent' => 'discovery', 'shopping_goal' => 'browse', 'category_key' => 'monitor', 'search_query' => 'monitor'],
    ], false, [], null, 'en');

    expect($result['presentation']['sections'][0])->toMatchArray(['outcome' => 'clarify', 'products' => [], 'actions' => []])
        ->and($result['presentation']['sections'][1]['products'][0]['id'])->toBe($monitor->id)
        ->and($result['state']['multipart_sections'][0]['constraints']['shopping_pending'])->toBe(['host'])
        ->and($result['state']['multipart_sections'][0]['product_ids'])->toBe([]);
});

test('expressly browsing resumes a pending request without assuming device compatibility', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $ram = Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))
        ->create(['name' => 'Atlas RAM DDR4', 'price' => 900, 'discount_price' => null]);
    $initial = $this->postJson('/api/v1/chatbot', ['message' => 'Suggest RAM under PHP 1000'])->assertOk()
        ->assertJsonPath('data.presentation.outcome', 'clarify');

    $this->postJson('/api/v1/chatbot', ['message' => 'Just show me options', 'context_token' => $initial->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'browse')
        ->assertJsonPath('data.presentation.products.0.id', $ram->id);
});

test('a generic RAM host reply keeps the model question pending until the exact model is supplied', function (string $hostReply) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $board = Product::factory()->available()->for(Category::factory()->state(['name' => 'Motherboard']))
        ->create(['name' => 'Atlas Board A470', 'product_code' => 'AT-A470']);
    $category = Category::factory()->create(['name' => 'RAM']);
    $review = function (Product $product, string $type, array $specifications): void {
        $profile = ProductComponentProfile::factory()->for($product)->create([
            'component_type' => $type, 'current_revision' => 1, 'review_status' => 'approved',
        ]);
        ComponentSpecificationRevision::factory()->create([
            'product_component_profile_id' => $profile->id, 'specifications' => $specifications, 'review_status' => 'approved',
        ]);
    };
    $review($board, 'motherboard', ['memory_generations' => ['DDR4'], 'dimm_slots' => 4,
        'maximum_memory_gb' => 32, 'maximum_memory_speed_mts' => 3200, 'ecc_supported' => false, 'registered_memory_supported' => false]);
    $matching = Product::factory()->available()->for($category)->create(['name' => 'Atlas DDR4 RAM', 'price' => 900, 'discount_price' => null]);
    $incompatible = Product::factory()->available()->for($category)->create(['name' => 'Echo DDR5 RAM', 'price' => 800, 'discount_price' => null]);
    $laptopRam = Product::factory()->available()->for($category)->create(['name' => 'Orion DDR4 SO-DIMM', 'price' => 850, 'discount_price' => null]);
    Product::factory()->available()->for($category)->create(['name' => 'Unreviewed DDR4 RAM', 'price' => 700, 'discount_price' => null]);
    foreach ([[$matching, 'DDR4'], [$incompatible, 'DDR5'], [$laptopRam, 'DDR4']] as [$part, $generation]) {
        $review($part, 'memory', ['memory_generation' => $generation, 'capacity_gb' => 8,
            'speed_mts' => 3200, 'ecc' => false, 'registered' => false]);
    }
    $first = $this->postJson('/api/v1/chatbot', ['message' => 'Can you suggest a RAM for me?'])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify')
        ->assertJsonPath('data.message', 'Is the RAM for a laptop or a desktop PC (system unit)? Please share the exact laptop or motherboard model.');

    $partial = $this->postJson('/api/v1/chatbot', ['message' => $hostReply, 'context_token' => $first->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify')
        ->assertJsonPath('data.message', 'What is the exact model of your motherboard?')
        ->assertJsonCount(0, 'data.presentation.products')->assertJsonCount(0, 'data.presentation.actions');

    $answer = $this->postJson('/api/v1/chatbot', ['message' => 'AT-A470', 'context_token' => $partial->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'answer')
        ->assertJsonCount(1, 'data.presentation.products')
        ->assertJsonPath('data.presentation.products.0.id', $matching->id);
    expect($answer->json('data.message'))->toContain('available checks')->not->toContain('Echo DDR5 RAM', 'Unreviewed DDR4 RAM');
})->with(['motherboard', 'motherboard ram', 'pc ram', 'system unit', 'system unit ram', 'in standard motherboard']);

test('a laptop RAM follow-up asks for the laptop model and preserves the laptop RAM search', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $this->withSession([]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $category = Category::factory()->create(['name' => 'RAM']);
    $laptopRam = Product::factory()->available()->for($category)->create(['name' => 'Orion DDR4 SO-DIMM']);
    Product::factory()->available()->for($category)->create(['name' => 'Atlas desktop DDR4 RAM']);
    $initial = $this->postJson('/chatbot', ['message' => 'Can you suggest a RAM for me?'])->assertOk();

    $partial = $this->postJson('/chatbot', ['message' => 'laptop ram', 'context_token' => $initial->json('context_token')])
        ->assertOk()->assertJsonPath('presentation.outcome', 'clarify')
        ->assertJsonPath('message', 'What is the exact model of your laptop?')
        ->assertJsonCount(0, 'presentation.products');

    $this->postJson('/chatbot', ['message' => 'Just show me options', 'context_token' => $partial->json('context_token')])
        ->assertOk()->assertJsonPath('presentation.outcome', 'browse')
        ->assertJsonCount(1, 'presentation.products')->assertJsonPath('presentation.products.0.id', $laptopRam->id);
});

test('an explicit motherboard search can leave a pending RAM recommendation', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $this->withSession([]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    $board = Product::factory()->available()->for(Category::factory()->state(['name' => 'Motherboard']))
        ->create(['name' => 'Atlas Board A470']);
    $initial = $this->postJson('/chatbot', ['message' => 'Can you suggest a RAM for me?'])->assertOk()
        ->assertJsonPath('presentation.outcome', 'clarify');

    $this->postJson('/chatbot', ['message' => 'Show me motherboards', 'context_token' => $initial->json('context_token')])
        ->assertOk()->assertJsonPath('presentation.products.0.id', $board->id);
});

test('offline dialogue evaluation preserves a recommendation when a customer repeats its subject with a budget', function () {
    $category = Category::factory()->create(['name' => 'Laptops & Desktops']);
    $laptop = Product::factory()->available()->for($category)->create([
        'name' => 'LAPTOP Atlas Study L900', 'price' => 9500, 'discount_price' => null,
    ]);
    Product::factory()->available()->for($category)->create(['name' => 'LAPTOP Atlas Limit L1000', 'price' => 10000, 'discount_price' => null]);
    $disk = $this->fakeIsolatedStorage('local');
    $disk->put('shopping-continuity.json', json_encode([[
        'id' => 'shopping-continuity',
        'language' => 'en',
        'messages' => ['hey can you suggest a laptop?', 'laptop under 1ok', 'mostly for school'],
        'expected_turns' => [
            ['turn' => 1, 'clarification' => true, 'entities' => ['product_ids' => []]],
            ['turn' => 2, 'intent' => 'recommendation', 'operation' => 'refine', 'clarification' => true, 'entities' => ['product_ids' => []],
                'constraints' => ['price' => ['maximum' => '10000.00', 'maximum_inclusive' => false]]],
            ['turn' => 3, 'clarification' => false, 'entities' => ['product_ids' => [$laptop->id]]],
        ],
    ]], JSON_THROW_ON_ERROR));
    $exit = Artisan::call('chatbot:evaluate', ['--dataset' => $disk->path('shopping-continuity.json')]);
    $report = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

    expect($exit)->toBe(0);
    expect($report['results'][0]['turns'][0]['presentation']['intro'])->toContain('budget');
    expect($report['results'][0]['turns'][1]['presentation']['intro'])->toBe('What will you mainly use it for?');
    expect($report['results'][0]['turns'][1]['presentation']['actions'])->toBe([]);
    Http::assertNothingSent();
});

test('short public shopping questions can resume after a support interruption', function () {
    config(['ai_integration.enabled' => false, 'ai_integration.dialogue_repair' => true, 'scout.driver' => 'null']);
    $send = fn (string $message, ?string $token = null) => $this->postJson('/api/v1/chatbot', [
        'message' => $message, 'context_token' => $token,
    ])->assertOk();
    $initial = $send('Can suggest a laptop for me?')->assertJsonPath('data.presentation.outcome', 'clarify');
    $budget = $send('for the laptop, under PHP 10k', $initial->json('data.context_token'))
        ->assertJsonPath('data.presentation.intro', 'What will you mainly use it for?');
    $support = $send('What payment methods do you accept?', $budget->json('data.context_token'));
    $resumed = $send('back to the product question', $support->json('data.context_token'))
        ->assertJsonPath('data.presentation.intro', 'What will you mainly use it for?')
        ->assertJsonCount(0, 'data.presentation.products');
    expect($resumed->json('data.context_token'))->not->toBeNull();
});

test('a verified public shopping subject survives an overly broad model clarification', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.gemini.max_calls' => 3,
        'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    ChatbotUnderstandingAgent::fake([[
        'outcome' => 'clarify', 'intent' => 'discovery', 'language' => 'en', 'category_key' => 'other',
        'search_query' => '', 'product_mentions' => [], 'attributes' => [], 'maximum_php' => null, 'excluded_brands' => [],
        'brand' => '', 'capacity' => '', 'use_case' => '', 'reference' => 'new', 'position' => 0, 'clarification' => 'missing_details',
    ]])->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $initial = $this->postJson('/api/v1/chatbot', ['message' => 'Any recommendations for a laptop?'])->assertOk()
        ->assertJsonPath('data.presentation.outcome', 'clarify')
        ->assertJsonCount(0, 'data.presentation.products');
    expect($initial->json('data.message'))->toContain('budget');
    $this->postJson('/api/v1/chatbot', ['message' => 'laptop under 1ok', 'context_token' => $initial->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.intro', 'What will you mainly use it for?')
        ->assertJsonCount(0, 'data.presentation.products');
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
});

test('an explicit public topic switch leaves a pending recommendation out of the new results', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'Laptops & Desktops']))
        ->create(['name' => 'LAPTOP Atlas L96', 'price' => 8500, 'discount_price' => null]);
    $router = Product::factory()->available()->for(Category::factory()->state(['name' => 'Networking']))
        ->create(['name' => 'Atlas Wi-Fi Router N300', 'price' => 1200, 'discount_price' => null]);
    $pending = $this->postJson('/api/v1/chatbot', ['message' => 'Hey can you suggest a laptop?'])->assertOk()
        ->assertJsonPath('data.presentation.outcome', 'clarify');

    $reply = $this->postJson('/api/v1/chatbot', ['message' => 'Show me routers under 2ok', 'context_token' => $pending->json('data.context_token')])
        ->assertOk()->assertJsonCount(1, 'data.presentation.products')
        ->assertJsonPath('data.presentation.products.0.id', $router->id);
    expect($reply->json('data.message'))->not->toContain('LAPTOP Atlas L96', 'What will you mainly use it for?');
});

test('a greeting and a mixed public request can answer a branch question while shopping is pending', function () {
    config(['ai_integration.enabled' => false, 'ai_integration.dialogue_repair' => true, 'scout.driver' => 'null']);
    Branch::factory()->create(['city' => 'Sagay City', 'address' => 'Verified storefront address']);

    $reply = $this->postJson('/api/v1/chatbot', ['message' => 'Hey where is the Sagay branch? Can you suggest a laptop?'])
        ->assertOk()->assertJsonCount(2, 'data.presentation.sections');
    expect($reply->json('data.presentation.sections.0.intro'))->toContain('Verified storefront address');
    expect($reply->json('data.presentation.sections.1'))->toMatchArray(['outcome' => 'clarify', 'products' => [], 'actions' => []]);
});

test('amount shorthand normalization keeps boundaries and model identifiers intact', function () {
    $price = app(ChatbotPriceIntent::class);
    expect($price->resolve('laptop under 1ok.'))->toMatchArray(['maximum' => '10000.00', 'maximum_inclusive' => false])
        ->and($price->resolve('up to PHP 2o0k'))->toMatchArray(['maximum' => '200000.00', 'maximum_inclusive' => true])
        ->and($price->normalizeAmountTypos('Atlas LT-1ok'))->toBe('Atlas LT-1ok')
        ->and($price->normalizeAmountTypos('under 1ok-Pro'))->toBe('under 1ok-Pro');
});

test('a Hiligaynon monitor request retains its floor and accepts a later budget correction', function () {
    config(['ai_integration.enabled' => false, 'ai_integration.dialogue_repair' => true, 'scout.driver' => 'null']);
    Http::fake();
    $category = Category::factory()->create(['name' => 'Monitor']);
    $below = Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Mini', 'price' => 800, 'discount_price' => null]);
    $boundary = Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Basic', 'price' => 1000, 'discount_price' => null]);
    $above = Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Plus', 'price' => 2000, 'discount_price' => null]);
    $send = fn (string $message, ?string $token = null) => $this->postJson('/api/v1/chatbot', [
        'message' => $message, 'context_token' => $token,
    ])->assertOk();

    $first = $send('maka suggest ka sakon sa monitor na indi mag nubo sa 1k?')
        ->assertJsonCount(2, 'data.presentation.products')->assertJsonPath('data.language', 'hil');
    expect(array_column($first->json('data.presentation.products'), 'id'))->toEqualCanonicalizing([$boundary->id, $above->id]);

    $followUp = $send('sa akon pc', $first->json('data.context_token'))
        ->assertJsonCount(2, 'data.presentation.products');
    expect(array_column($followUp->json('data.presentation.products'), 'id'))->toEqualCanonicalizing([$boundary->id, $above->id]);

    $budget = $send('ang budget is 1k', $followUp->json('data.context_token'))
        ->assertJsonCount(2, 'data.presentation.products');
    expect(array_column($budget->json('data.presentation.products'), 'id'))->toEqualCanonicalizing([$below->id, $boundary->id]);
    $send('Bisan ano nga presyo', $budget->json('data.context_token'))->assertJsonCount(3, 'data.presentation.products');
    Http::assertNothingSent();
});

test('a short purpose answers a pending recommendation across peripheral categories', function (string $categoryName, string $subject, string $answer) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => $categoryName]))
        ->create(['name' => "Atlas {$subject} Pro", 'price' => 1500, 'discount_price' => null]);

    $pending = $this->postJson('/api/v1/chatbot', ['message' => "Suggest a {$subject}"])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify');

    $this->postJson('/api/v1/chatbot', ['message' => $answer, 'context_token' => $pending->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.products.0.id', $product->id);
})->with([['Peripherals', 'Keyboard', 'gaming'], ['Monitor', 'Monitor', 'pang-eskwela']]);

test('a Hiligaynon recommendation keeps both price bounds when model understanding fails', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.full_catalog_pipeline' => true,
        'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    $category = Category::factory()->create(['name' => 'Monitor']);
    Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Basic', 'price' => 999, 'discount_price' => null]);
    $match = Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Plus', 'price' => 1200, 'discount_price' => null]);
    Product::factory()->available()->for($category)->create(['name' => 'Atlas Monitor Premium', 'price' => 2100, 'discount_price' => null]);
    ChatbotUnderstandingAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $this->postJson('/api/v1/chatbot', ['message' => 'suggest sakon sa monitor na indi mag nubo sa 1k indi maglapaw sa 2k?'])
        ->assertOk()->assertJsonPath('data.source', 'fallback')->assertJsonPath('data.language', 'hil')
        ->assertJsonCount(1, 'data.presentation.products')->assertJsonPath('data.presentation.products.0.id', $match->id);
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
});
