<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Models\Category;
use App\Models\ComponentSpecificationRevision;
use App\Models\Product;
use App\Models\ProductComponentProfile;
use App\Repositories\Catalog\ProductCatalogRepository;
use App\Services\Chatbot\ChatbotMultipartResponse;

test('a RAM budget does not replace the missing compatibility detail', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Atlas RAM DDR4', 'price' => 900]);
    $this->partialMock(ProductCatalogRepository::class)->shouldNotReceive('chatbotCandidates');

    $initial = $this->postJson('/api/v1/chatbot', ['message' => 'Can you suggest me a RAM?'])->assertOk()
        ->assertJsonPath('data.presentation.outcome', 'clarify')->assertJsonCount(0, 'data.presentation.products')
        ->assertJsonCount(0, 'data.presentation.actions');
    $budget = $this->postJson('/api/v1/chatbot', ['message' => 'under 1k', 'context_token' => $initial->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify')->assertJsonCount(0, 'data.presentation.products');
    expect($budget->json('data.message'))->toContain('laptop or motherboard')->not->toContain('Atlas RAM DDR4');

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

test('a supplied exact model admits only candidates that pass the reviewed pair checks', function () {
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
    Product::factory()->available()->for($category)->create(['name' => 'Unreviewed DDR4 RAM', 'price' => 700, 'discount_price' => null]);
    foreach ([[$matching, 'DDR4'], [$incompatible, 'DDR5']] as [$part, $generation]) {
        $review($part, 'memory', ['memory_generation' => $generation, 'capacity_gb' => 8,
            'speed_mts' => 3200, 'ecc' => false, 'registered' => false]);
    }
    $first = $this->postJson('/api/v1/chatbot', ['message' => 'Can you suggest some RAM under PHP 1000?'])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'clarify');

    $answer = $this->postJson('/api/v1/chatbot', ['message' => 'AT-A470', 'context_token' => $first->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.presentation.outcome', 'answer')
        ->assertJsonCount(1, 'data.presentation.products')
        ->assertJsonPath('data.presentation.products.0.id', $matching->id);
    expect($answer->json('data.message'))->toContain('available checks')->not->toContain('Echo DDR5 RAM', 'Unreviewed DDR4 RAM');
});
