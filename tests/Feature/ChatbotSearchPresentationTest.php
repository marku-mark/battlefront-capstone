<?php

use App\Actions\Chatbot\Context\ResolveProductContext;
use App\Actions\Chatbot\RenderChatbotFallback;
use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotIntentAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Enums\ChatbotQueryCategory;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Repositories\Catalog\CatalogSearch;
use App\Repositories\Catalog\ProductCatalogRepository;
use App\Services\Chatbot\ChatbotConversation;
use App\Services\Chatbot\ChatbotConversationToken;
use App\Services\Chatbot\ChatbotLanguage;
use App\Services\Chatbot\ChatbotPresentation;
use App\Services\Chatbot\PublicChatbotQuery;
use App\Services\Chatbot\SemanticCatalogCandidates;

test('chatbot discovery distinguishes provider outage, empty matches, and filtered candidates', function () {
    $category = Category::factory()->create(['name' => 'Printer']);
    $available = Product::factory()->for($category)->available()->create(['name' => 'PRINTER EPSON L3210']);
    $inactive = Product::factory()->for($category)->create(['name' => 'PRINTER CANON G3010', 'is_active' => false]);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->times(5)
        ->andReturn(null, null, [], [$inactive->id], [$available->id]);
    $catalog = app(ProductCatalogRepository::class);

    $outage = $catalog->chatbotDiscovery('printer', useProvider: true);
    expect($outage['provider'])->toBe('unavailable')
        ->and($outage['products']->modelKeys())->toBe([$available->id]);

    $alreadySearched = $catalog->chatbotDiscovery('printer', useProvider: true, localAlreadySearched: true);
    expect($alreadySearched['provider'])->toBe('unavailable')
        ->and($alreadySearched['products'])->toBeEmpty();

    expect($catalog->chatbotDiscovery('printer', useProvider: true)['provider'])->toBe('empty')
        ->and($catalog->chatbotDiscovery('printer', useProvider: true)['provider'])->toBe('filtered')
        ->and($catalog->chatbotDiscovery('printer', useProvider: true)['provider'])->toBe('matched');

    $local = $catalog->chatbotDiscovery('printer', useProvider: false);
    expect($local['provider'])->toBe('not_attempted')
        ->and($local['products']->modelKeys())->toBe([$available->id]);
});

test('an earlier Hiligaynon price choice resumes its original RAM search with current facts', function () {
    config(['scout.driver' => 'null', 'ai_integration.memory.enabled' => true, 'ai_integration.localization_enabled' => true]);
    $memory = Category::factory()->create(['name' => 'RAM']);
    $budgetRam = Product::factory()->available()->for($memory)->create([
        'name' => 'Atlas DDR4 RAM', 'price' => 850, 'discount_price' => null,
    ]);
    $premiumRam = Product::factory()->available()->for($memory)->create([
        'name' => 'Beacon DDR4 RAM', 'price' => 1450, 'discount_price' => null,
    ]);
    $storage = Category::factory()->create(['name' => 'SSD']);
    $ssd = Product::factory()->available()->for($storage)->create([
        'name' => 'Beacon SATA SSD', 'price' => 850, 'discount_price' => null,
    ]);
    $this->withSession([]);
    $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());

    $first = $this->postJson('/chatbot', ['message' => 'May ara kamo RAM under 1k?'])->assertOk();
    $choice = collect($first->json('presentation.choices'))->firstWhere('label', 'Bisan ano nga presyo');
    $first->assertJsonPath('presentation.products.0.id', $budgetRam->id)
        ->assertJsonCount(1, 'presentation.products');
    expect($choice)->not->toBeNull();

    $latest = $this->postJson('/chatbot', [
        'message' => 'Do you have Beacon SATA SSD?', 'context_token' => $first->json('context_token'),
    ])->assertOk()->assertJsonPath('presentation.products.0.id', $ssd->id);
    $premiumRam->update(['price' => 1550]);

    $resumed = $this->postJson('/chatbot', [
        'message' => $choice['question'],
        'context_token' => $latest->json('context_token'),
        'choice_token' => $first->json('presentation.choice_context'),
    ])->assertOk()->assertJsonCount(2, 'presentation.products');

    expect(collect($resumed->json('presentation.products'))->keyBy('id')->get($premiumRam->id)['price'])->toBe('1550.00');
    expect($resumed->json('message'))->not->toContain($ssd->name);
    $this->postJson('/chatbot', [
        'message' => 'under 1k', 'context_token' => $resumed->json('context_token'),
    ])->assertOk()->assertJsonCount(1, 'presentation.products')->assertJsonPath('presentation.products.0.id', $budgetRam->id);
});

test('a choice token rejects tampering, another owner, a different choice, and expiry', function () {
    $tokens = app(ChatbotConversationToken::class);
    $subject = 'api:guest:guest';
    $token = $tokens->encodeChoice(['active' => 'product'], ['Any price'], $subject);
    $other = $tokens->encodeChoice(['active' => 'product'], ['Any price'], 'another-session:guest');

    $this->postJson('/api/v1/chatbot', ['message' => 'Any price', 'choice_token' => $token])->assertOk();
    foreach ([[$token.'broken', 'Any price'], [$other, 'Any price'], [$token, 'Any brand']] as [$choiceToken, $message]) {
        $this->postJson('/api/v1/chatbot', ['message' => $message, 'choice_token' => $choiceToken])
            ->assertUnprocessable()->assertJsonValidationErrors('choice_token');
    }
    $this->travel(16)->minutes();
    $this->postJson('/api/v1/chatbot', ['message' => 'Any price', 'choice_token' => $token])
        ->assertUnprocessable()->assertJsonValidationErrors('choice_token');
});

test('the final formatter removes repeated names and facts while keeping recommendations and warnings', function (string $details) {
    $formatter = app(ChatbotPresentation::class);
    $card = [
        'id' => 7, 'name' => 'Atlas RAM', 'price' => 900, 'stock' => 'In stock at Sagay',
        'labels' => ['name' => 'Product name', 'price' => 'Price', 'stock' => 'Availability', 'view' => 'View Product'],
    ];
    $presentation = $formatter->finalize([
        'intro' => "Here are matching options:\n- **Atlas RAM**\n\n".$details,
        'products' => [$card, $card],
        'query' => 'RAM',
        'actions' => [['kind' => 'catalog', 'query' => 'RAM'], ['kind' => 'product', 'id' => 7], ['kind' => 'branches']],
    ], 'en');

    expect($presentation['intro'])->toBe("Here are matching options:\n\nAtlas RAM requires a DDR4 board.")
        ->and($presentation['products'])->toBe([$card])
        ->and($presentation['actions'])->toBe([['kind' => 'product', 'id' => 7], ['kind' => 'branches']]);
    expect(substr_count($formatter->plainText($presentation, ''), 'PHP 900.00'))->toBe(1);
})->with([
    'Atlas RAM costs PHP 900.00. Atlas RAM requires a DDR4 board.',
    'Atlas RAM costs PHP 900.00 and requires a DDR4 board.',
]);

test('conversational stock summaries leave one natural opening above authoritative cards', function (string $summary, string $opening) {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini',
        'message' => $summary."\n\nCheck your connector before buying.",
    ], ['products' => [
        ['id' => 7, 'name' => 'AOC Gaming Keyboard GK410"', 'price' => '1500.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 2]],
        ['id' => 8, 'name' => 'Atlas Keyboard', 'price' => '650.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 1]],
    ]], 'may keyboard kamo?', null, 'hil');

    expect($presentation['intro'])->toBe($opening."\n\nCheck your connector before buying.");
    expect(array_column($presentation['products'], 'id'))->toBe([7, 8]);
})->with([
    ['May ara kami sang mga keyboard sa Sagay branch: AOC Gaming Keyboard GK410 (PHP 1,500.00, 2 left), and Atlas Keyboard (PHP 650.00, 1 left).', 'May ara kami sang mga keyboard sa Sagay branch:'],
    ['May ara kami sang mga keyboard sa Sagay branch. AOC Gaming Keyboard GK410 (PHP 1,500.00, 2 left), and Atlas Keyboard (PHP 650.00, 1 left).', 'May ara kami sang mga keyboard sa Sagay branch.'],
]);

test('Hiligaynon stock summaries leave quantities to the cards in single and multipart replies', function (string $status, string $opening, bool $multipart) {
    config(['ai_integration.localization_enabled' => true]);
    $formatter = app(ChatbotPresentation::class);
    $products = [
        ['id' => 7, 'name' => 'Atlas RAM', 'price' => '900.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 5]],
        ['id' => 8, 'name' => 'Orion RAM', 'price' => '1200.00', 'inventory' => ['status' => $status, 'quantity' => $status === 'low_stock' ? 3 : null]],
    ];
    $stockList = 'May yara man kami sang Atlas RAM (lima ka stock) kag Orion RAM (tatlo ka stock) sa Sagay.';
    $advice = 'Susiha ang specifications sang motherboard.';
    $section = $formatter->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'fallback', 'message' => 'Here are the matches.',
    ], ['products' => $products], 'May ara kamo RAM?', null, 'hil');
    if ($multipart) {
        $section = [...$section, 'heading' => 'RAM', 'intro' => "$stockList $advice"];
        $reply = $formatter->finalize(['sections' => [$section]], 'hil');
        $section = $reply['sections'][0];
    } else {
        $section = $formatter->build([
            'category' => ChatbotQueryCategory::Product, 'source' => 'gemini', 'message' => "$stockList $advice",
        ], ['products' => $products], 'May ara kamo RAM?', null, 'hil');
        $reply = $formatter->finalize($section, 'hil');
        $section = $reply;
    }

    expect($section['intro'])->toBe("$opening $advice");
    expect($section['products'][1]['link_available'])->toBe($status === 'low_stock');
    $text = $formatter->plainText($reply, '');
    expect(substr_count($text, 'Atlas RAM'))->toBe(1)
        ->and(substr_count($text, 'Orion RAM'))->toBe(1)
        ->and($text)->toContain('PHP 900.00', 'PHP 1,200.00', '5 ang available')
        ->not->toContain('lima ka stock', 'tatlo ka stock');
})->with([
    'single search' => ['low_stock', 'May stock sini nga mga produkto sa Sagay branch.', false],
    'multipart search' => ['low_stock', 'May stock sini nga mga produkto sa Sagay branch.', true],
    'unavailable stock' => ['out_of_stock', 'Ari ang mga produkto nga nagaigo sa imo ginapangita.', false],
    'unconfirmed stock' => ['unknown', 'Ari ang mga produkto nga nagaigo sa imo ginapangita.', false],
]);

test('web and mobile retain advice after a duplicate product price field', function (string $endpoint, string $prefix) {
    config([
        'ai_integration.enabled' => true,
        'ai_integration.gemini.max_calls' => 2,
        'ai_integration.gemini.validation_enabled' => true,
    ]);
    $storage = Category::factory()->create(['name' => 'Storage']);
    $first = Product::factory()->for($storage)->create(['name' => 'Atlas SSD', 'price' => 2000, 'discount_price' => null]);
    $second = Product::factory()->for($storage)->create(['name' => 'Orion SSD', 'price' => 3000, 'discount_price' => null]);
    Inventory::factory()->for($first)->create(['quantity' => 10]);
    Inventory::factory()->for($second)->create(['quantity' => 10]);
    $advice = 'Check the connector before buying.';
    $comparison = 'Atlas SSD has the lower listed price.';
    $answer = "Product name: Atlas SSD\nPrice: PHP 2,000.00. **Check the connector** before buying.\nAvailability: In stock at Sagay\n\n**Price:** $comparison";
    ChatbotEvidenceAgent::fake([[
        'evidence_ids' => ['product:'.$first->id, 'product:'.$second->id], 'answer' => $answer,
    ]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve']])->preventStrayPrompts();
    if ($prefix === '') {
        $this->withSession([])->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }

    $response = $this->postJson($endpoint, ['message' => 'Compare Atlas SSD versus Orion SSD prices'])
        ->assertOk()->assertJsonPath($prefix.'source', 'gemini')
        ->assertJsonPath($prefix.'presentation.intro', "$advice\n\nPrice: $comparison");

    $text = $response->json($prefix.'message');
    expect($text)->toContain($advice, $comparison, 'Price: PHP 3,000.00')->not->toContain('**');
    expect(substr_count($text, 'PHP 2,000.00'))->toBe(1);
})->with([
    'web' => ['/chatbot', ''],
    'mobile' => ['/api/v1/chatbot', 'data.'],
]);

test('paired bold markers are removed from assistant prose without changing technical asterisks', function () {
    $formatter = app(ChatbotPresentation::class);

    $presentation = $formatter->finalize([
        'intro' => '**Check the connector** on the 3*5dBi model.',
        'follow_up' => 'Would you like **another option**? Keep X**Y**Z as written.',
    ], 'en');

    expect($presentation['intro'])->toBe('Check the connector on the 3*5dBi model.')
        ->and($presentation['follow_up'])->toBe('Would you like another option? Keep X**Y**Z as written.');
});

test('product name fields and explanatory price lines preserve their advice', function () {
    $formatter = app(ChatbotPresentation::class);

    $intro = $formatter->withoutProductFields(
        "Product name: Atlas SSD. Check your available slots.\nPrice: Installation labor is separate.",
        [['name' => 'Atlas SSD']],
        'en',
    );

    expect($intro)->toBe("Check your available slots.\n\nPrice: Installation labor is separate.");
});

test('product cards do not leave an orphaned Hiligaynon article after the opening', function () {
    $products = [
        ['id' => 7, 'name' => 'BIOSTAR H610M Motherboard', 'price' => '3600.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 1]],
        ['id' => 8, 'name' => 'Biostar B450M Motherboard AM4', 'price' => '3200.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 2]],
    ];
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product,
        'source' => 'gemini',
        'message' => 'May ara kami motherboard diri sa Sagay. Ang BIOSTAR H610M Motherboard (PHP 3,600.00) kag Biostar B450M Motherboard AM4 (PHP 3,200.00).',
    ], ['products' => $products], 'ara pod mo motherboard?', null, 'hil');

    expect($presentation['intro'])->toBe('May ara kami motherboard diri sa Sagay.');
    expect(array_column($presentation['products'], 'name'))->toBe(array_column($products, 'name'));
});

test('availability openings leave repeated product names to their cards', function (string $language, string $summary, string $opening) {
    config(['ai_integration.localization_enabled' => true]);
    $products = [
        ['id' => 7, 'name' => 'BIOSTAR H610M Motherboard', 'price' => '3600.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 1]],
        ['id' => 8, 'name' => 'Biostar B450M Motherboard AM4', 'price' => '3200.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 2]],
    ];
    $note = 'Check socket compatibility before buying.';

    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini', 'message' => $summary.' '.$note,
    ], ['products' => $products], 'motherboard availability?', null, $language);

    expect($presentation['intro'])->toBe($opening.' '.$note);
    expect(array_column($presentation['products'], 'name'))->toBe(array_column($products, 'name'));
    expect($presentation['products'][0]['price'])->toBe('3600.00');
    expect($presentation['products'][0]['stock'])->toContain('1');
})->with([
    'Hiligaynon' => ['hil', 'May ara kami sang BIOSTAR H610M Motherboard, kag Biostar B450M Motherboard AM4 sa Sagay.', 'May stock sini nga mga produkto sa Sagay branch.'],
    'Cebuano' => ['ceb', 'Naa mi BIOSTAR H610M Motherboard ug Biostar B450M Motherboard AM4 sa Sagay.', 'Adunay stock niining mga produkto sa Sagay branch.'],
    'Tagalog' => ['tl', 'Mayroon po kaming BIOSTAR H610M Motherboard at Biostar B450M Motherboard AM4 sa Sagay.', 'May stock ng mga produktong ito sa Sagay branch.'],
    'English' => ['en', 'Yes, we have **BIOSTAR H610M Motherboard** and **Biostar B450M Motherboard AM4** in stock at Sagay.', 'These matching products are available at the Sagay branch.'],
    'English without a branch claim' => ['en', 'We have BIOSTAR H610M Motherboard (PHP 3,600.00) and Biostar B450M Motherboard AM4 (PHP 3,200.00).', 'Here are the products matching your request.'],
]);

test('inline follow-up lists leave names and prices to the product cards', function (string $language, string $question, string $opening, string $listing, string $note, array $names = ['Atlas RAM (DDR4)', 'Beacon RAM']) {
    $products = [
        ['id' => 7, 'name' => $names[0], 'price' => '900.00', 'inventory' => ['status' => 'low_stock', 'quantity' => 2]],
        ['id' => 8, 'name' => $names[1], 'price' => '1600.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 5]],
    ];

    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini', 'message' => $opening.' '.$listing.' '.$note,
    ], ['products' => $products], $question, null, $language);

    expect($presentation['intro'])->toBe($opening.' '.$note);
    expect(array_column($presentation['products'], 'name'))->toBe($names);
    expect(array_column($presentation['products'], 'price'))->toBe(['900.00', '1600.00']);
})->with([
    'Cebuano priced list' => ['ceb', 'naa pod mo ram?', 'Oo, naa kami stock sa mosunod nga RAM sa among branch sa Sagay:', 'Atlas RAM (DDR4) (PHP 900.00), ug Beacon RAM (PHP 1,600.00).', 'Susiha ang klase sa RAM sa imong motherboard.'],
    'Cebuano Wi-Fi opening' => ['ceb', 'naa pod mo wifi?', 'Oo, naa kami mga WiFi product nga available diri sa Sagay:', 'Atlas WiFi Router, ug Beacon WiFi Adapter.', 'Susiha ang specifications.', ['Atlas WiFi Router', 'Beacon WiFi Adapter']],
    'Hiligaynon' => ['hil', 'may ara man kamo RAM?', 'Huo, may ara kami sang RAM sa amon branch sa Sagay:', 'Atlas RAM (DDR4) (₱900.00), kag Beacon RAM (₱1,600.00).', 'Tan-awa ang specifications sang motherboard.'],
    'Tagalog' => ['tl', 'meron din po ba kayong RAM?', 'Oo, mayroon po kaming RAM sa aming branch sa Sagay:', 'Atlas RAM (DDR4) (Presyo: ₱900.00) at Beacon RAM (Presyo: ₱1,600.00).', 'Tingnan po ang specifications ng motherboard.'],
    'English' => ['en', 'Do you also have RAM?', 'Yes, we have RAM in stock at Sagay:', '**Atlas RAM (DDR4)** (PHP 900.00) and **Beacon RAM** (PHP 1,600.00).', 'Check your motherboard specifications.'],
]);

test('interpreted filters offer explicit removals without being counted as clarification', function () {
    $presentation = app(ChatbotPresentation::class)->build(['category' => ChatbotQueryCategory::Product, 'message' => 'Matching products.'], [
        'selection_constraints' => ['brand' => 'Atlas', 'excluded_brands' => ['Beacon'], 'price' => ['maximum' => '3000.00', 'maximum_inclusive' => false]],
    ], 'RAM under PHP 3000', null, 'tl');
    expect($presentation['clarification'])->toBeFalse();
    expect($presentation['facts'][0]['value'])->toContain('Atlas', '3,000.00', 'Beacon');
    expect($presentation['choices'])->toHaveCount(2);
    foreach ($presentation['choices'] as $index => $choice) {
        expect(mb_strtolower(app(ChatbotLanguage::class)->canonical($choice['question'])))->toBe($index === 0 ? 'any brand' : 'any price');
    }
});

beforeEach(function () {
    Product::disableSearchSyncing();
    config(['scout.driver' => 'algolia']);
    $this->mock(CatalogSearch::class)->allows('matchingIds')->andReturn(null);
});

test('availability replies present catalog price and stock below the introduction', function () {
    config(['ai_integration.localization_enabled' => true]);
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product,
        'message' => "Oo, meron po.\n\nExample Laptop.\nOo. Stock sa Sagay: 1 ang available.",
    ], ['products' => [[
        'id' => 7, 'name' => 'Example Laptop', 'price' => '2200.00',
        'inventory' => ['status' => 'in_stock', 'quantity' => 5],
    ]]], 'meron po kayo laptop?', null, 'tl');

    expect($presentation['intro'])->toBe('Oo, meron po.')
        ->and($presentation['products'][0]['name'])->toBe('Example Laptop')
        ->and($presentation['products'][0]['price'])->toBe('2200.00')
        ->and($presentation['products'][0]['labels']['stock'])->toBe('Katayuan ng stock')
        ->and($presentation['products'][0]['stock'])->toBe('May stock sa Sagay — 5 ang available')
        ->and($presentation['facts'])->toBe([]);
});

test('product introductions and quantities follow the response language', function (string $language, string $intro, string $stock) {
    config(['ai_integration.localization_enabled' => true]);
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product,
        'message' => 'Example Laptop. Stock details.',
    ], ['products' => [[
        'id' => 7, 'name' => 'Example Laptop', 'price' => '2200.00',
        'inventory' => ['status' => 'out_of_stock', 'quantity' => 0],
    ]]], 'laptop', null, $language);

    expect($presentation['intro'])->toBe($intro)
        ->and($presentation['products'][0]['stock'])->toBe($stock);
})->with([
    ['en', 'Here are the products matching your request.', 'Out of stock at Sagay — 0 available'],
    ['tl', 'Narito po ang mga produktong tugma sa hinahanap ninyo.', 'Walang stock sa Sagay — 0 ang available'],
]);

test('branch discovery answers all published matches without a follow-up question', function () {
    $branches = array_map(fn (string $city): array => [
        'city' => $city, 'address' => $city.' address', 'contact_number' => '123',
        'email' => null, 'operating_hours' => '9 AM to 5 PM',
    ], ['Sagay', 'Bacolod']);
    $message = app(RenderChatbotFallback::class)->execute(
        ChatbotQueryCategory::Store, 'branches', ['branches' => $branches],
    );
    expect($message)->toContain('Sagay address', 'Bacolod address', '9 AM to 5 PM')
        ->not->toContain('Which branch', 'Please specify');
});

afterEach(function () {
    Product::enableSearchSyncing();
});

test('recognized device searches use local products before external search', function (string $query, string $category, string $name, string $accessory) {
    $category = Category::factory()->create(['name' => $category]);
    $product = Product::factory()->for($category)->available()->create(['name' => $name]);
    Product::factory()->for($category)->available()->create(['name' => $accessory, 'is_featured' => true]);
    $this->mock(CatalogSearch::class)->shouldNotReceive('matchingIds');
    $result = app(ResolveProductContext::class)->execute($query);
    expect(array_column($result['products'], 'id'))->toBe([$product->id]);
})->with([
    ['mouse', 'Peripherals', 'MOUSE LOGITECH M100', 'MOUSEPAD GAMING'],
    ['mice', 'Peripherals', 'MOUSE LOGITECH M100', 'MOUSEPAD GAMING'],
    ['CPU', 'Processor', 'AMD RYZEN 5 5600 PROCESSOR', 'CPU COOLER FAN'],
]);

test('short searches return live catalog facts for provider candidates', function (string $query) {
    config(['ai_integration.enabled' => false]);
    $product = Product::factory()->for(Category::factory()->create(['name' => 'Storage']))->available()->create(['name' => 'Kingston SSD 1TB Gaming Drive', 'price' => '2500.00']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([$product->id]);
    $result = app(ResolveProductContext::class)->execute($query);
    expect($result['products'][0]['id'])->toBe($product->id)
        ->and($result['products'][0]['price'])->toBe('2500.00');
})->with(['Kingston', 'Kingston drive', 'Kingston gaming drive', 'Kingston gaming solid drive', 'Kingston gaming solid state drive']);

test('empty indexed results fall back to current database products in the chatbot', function () {
    $product = Product::factory()->available()->create(['name' => 'Kingston Drive']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([]);
    expect(app(ResolveProductContext::class)->execute('Kingston')['products'][0]['id'])->toBe($product->id);
});

test('database fallback provides readable cards without generation', function () {
    config(['ai_integration.enabled' => false]);
    $product = Product::factory()->available()->create(['name' => 'Unique Kingston Drive', 'price' => '2500.00']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn(null);
    $result = app(ChatbotConversation::class)->respond('Kingston', null, null, 'search-test');
    expect($result['source'])->toBe('fallback')
        ->and($result['presentation']['products'][0]['id'])->toBe($product->id)
        ->and($result['message'])->toContain("\n\nUnique Kingston Drive\nPHP 2,500.00");
});

test('search candidates are bounded and current eligibility overrides indexed ids', function () {
    $products = Product::factory()->available()->count(5)->create(['brand' => 'Kingston']);
    $inactive = Product::factory()->available()->inactive()->create(['brand' => 'Kingston']);
    $unavailable = Product::factory()->create(['brand' => 'Kingston']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([...$products->modelKeys(), $inactive->id, $unavailable->id]);
    $products->first()->update(['price' => '1234.00', 'discount_price' => null, 'is_featured' => true]);
    $result = app(ResolveProductContext::class)->execute('Kingston');
    expect($result['products'])->toHaveCount(3);
    expect(array_column($result['products'], 'id'))->not->toContain($inactive->id, $unavailable->id);
    expect($result['products'][0]['price'])->toBe('1234.00');
});

test('web search response exposes cards and retains the text contract', function () {
    $product = Product::factory()->available()->create(['name' => 'Kingston Drive']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([$product->id]);
    $this->postJson('/chatbot', ['message' => 'Kingston'])->assertOk()
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('presentation.products.0.id', $product->id)
        ->assertJsonStructure(['message', 'source', 'context_token', 'language', 'presentation']);
});

test('capacity replies refine the current category and expired context cannot supply it', function () {
    $category = Category::factory()->create(['name' => 'Storage']);
    $product = Product::factory()->for($category)->available()->create(['name' => 'Kingston SSD 1TB']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([$product->id]);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('Kingston', null, null, 'capacity-test');
    $next = $chat->respond('1TB', null, $first['context_token'], 'capacity-test');
    expect($next['presentation']['query'])->toBe('Storage 1TB');
    $this->travel(16)->minutes();
    $expired = $chat->respond('1TB', null, $first['context_token'], 'capacity-test');
    expect($expired['presentation']['query'] ?? null)->not->toBe('Storage 1TB');
});

test('printer questions use shared catalog intent and return machines rather than ink', function (string $question) {
    $category = Category::factory()->create(['name' => 'Printer']);
    $printer = Product::factory()->for($category)->available()->create(['name' => 'PRINTER EPSON L3210 INK TANK', 'price' => '9000.00', 'discount_price' => null]);
    foreach (['BLACK', 'CYAN', 'MAGENTA', 'YELLOW'] as $color) {
        Product::factory()->for($category)->available()->create(['name' => 'INK EPSON T664 '.$color, 'is_featured' => true]);
    }
    Product::factory()->for($category)->available()->create(['name' => 'Printer Cable USB', 'is_featured' => true]);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn(null);

    $result = app(ResolveProductContext::class)->execute($question);
    expect(array_column($result['products'], 'id'))->toBe([$printer->id])
        ->and($result['products'][0]['price'])->toBe('9000.00');
})->with(['printer', 'What printers do you have?', 'What is the price of a printer?', 'May ara kamo printer?', 'Do you have a printre?']);

test('chatbot device searches follow shared category and primary-product rules with indexed ids or database fallback', function (string $question, string $categoryName, string $deviceName, string $accessoryName, bool $indexed) {
    $category = Category::factory()->create(['name' => $categoryName]);
    $device = Product::factory()->for($category)->available()->create(['name' => $deviceName]);
    $accessory = Product::factory()->for($category)->available()->create(['name' => $accessoryName, 'is_featured' => true]);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->atLeast()->once()->andReturn($indexed ? [$accessory->id, $device->id] : null);
    $result = app(ResolveProductContext::class)->execute($question);
    expect(array_column($result['products'], 'id'))->toBe([$device->id]);
})->with([
    ['Show me available monitors', 'Monitor', 'MONITOR ACER 24 INCH', 'Monitor Wall Mount Bracket'],
    ['Do you have a router?', 'Networking', 'ROUTER TP-LINK AX10', 'Router Cable Adapter'],
    ['What SSD do you have?', 'Storage', 'SSD KINGSTON 1TB', 'SSD Enclosure USB'],
    ['What keyboard is available?', 'Peripherals', 'KEYBOARD RAPOO K100', 'Keyboard Cover'],
    ['Show me a CPU cooler', 'Cooling Components', 'CPU COOLER DEEPCOOL AK400', 'CPU Thermal Paste'],
    ['Do you have a CPU coler?', 'Cooling Components', 'CPU COOLER DEEPCOOL AK400', 'CPU Thermal Paste'],
    ['Do you have UPS?', 'Power Accessories', 'UPS APC 650VA', 'UPS Battery Replacement'],
])->with([true, false]);

test('indexed subtype discovery removes unrelated matches and retries with live SQL when needed', function () {
    $category = Category::factory()->create(['name' => 'Peripherals']);
    $pad = Product::factory()->for($category)->available()->create(['name' => 'Atlas Mouse-Pad']);
    $mouse = Product::factory()->for($category)->available()->create(['name' => 'Atlas Optical Mouse', 'description' => 'Works with a mouse pad']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->once()->with('mousepad')->andReturn([$mouse->id]);

    $result = app(ResolveProductContext::class)->execute('Do you have a mouse pad?');

    expect(array_column($result['products'], 'id'))->toBe([$pad->id]);
});

test('explicit consumable and accessory requests still return the requested products', function (string $query, string $categoryName, string $name) {
    $product = Product::factory()->for(Category::factory()->create(['name' => $categoryName]))->available()->create(['name' => $name]);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn(null);
    $result = app(ResolveProductContext::class)->execute($query);
    expect(array_column($result['products'], 'id'))->toBe([$product->id]);
})->with([
    ['Do you have printer ink?', 'Printer', 'INK EPSON T664'],
    ['What printer cable do you have?', 'Printer', 'Printer Cable USB'],
    ['Do you have an SSD enclosure?', 'Storage', 'SSD Enclosure USB'],
]);

test('a printer request never substitutes ink when no printer machine is available', function () {
    Product::factory()->for(Category::factory()->create(['name' => 'Printer']))->available()->create(['name' => 'INK EPSON T664']);
    $result = app(ResolveProductContext::class)->execute('What printers do you have?');
    expect($result['resolution'])->toBe('not_found')->and($result['products'])->toBe([]);
});

test('web chatbot answers printer questions with live product cards', function () {
    $printer = Product::factory()->for(Category::factory()->create(['name' => 'Printer']))->available()->create(['name' => 'PRINTER EPSON L3210']);
    $this->postJson(route('chatbot.store'), ['message' => 'What printers do you have?'])
        ->assertOk()->assertJsonPath('presentation.products.0.id', $printer->id);
});

test('shared chatbot search preserves low stock boundaries', function () {
    $product = Product::factory()->for(Category::factory()->create(['name' => 'Printer']))->available()->create(['name' => 'PRINTER EPSON L3210']);
    $product->inventory->update(['quantity' => 2, 'reorder_level' => 3]);
    $result = app(ResolveProductContext::class)->execute('What printers do you have?');
    expect($result['products'][0]['inventory'])->toBe(['quantity' => 2, 'status' => 'low_stock']);
});

test('AI-enabled printer discovery uses authoritative catalog intent without scope or generation calls', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.gemini.max_calls' => 3]);
    $printer = Product::factory()->for(Category::factory()->create(['name' => 'Printer']))->available()->create(['name' => 'PRINTER EPSON L3210']);
    $reply = app(ChatbotConversation::class)->respond('What printers do you have?', null, null, 'ai-printer');
    expect($reply['presentation']['products'][0]['id'])->toBe($printer->id);
    ChatbotIntentAgent::assertNeverPrompted();
});

test('public classifier vocabulary includes shared catalog terms without customer identity text', function () {
    expect(app(PublicChatbotQuery::class)->minimize('printer ink UPS Maria Santos'))->toBe('printer ink ups');
});

test('category understanding and device filtering work without Algolia', function () {
    config(['scout.driver' => 'collection']);
    $category = Category::factory()->create(['name' => 'Printer']);
    $printer = Product::factory()->for($category)->available()->create(['name' => 'PRINTER EPSON L3210']);
    Product::factory()->for($category)->available()->create(['name' => 'INK EPSON T664', 'is_featured' => true]);
    $this->mock(SemanticCatalogCandidates::class)->shouldNotReceive('ids');
    $result = app(ResolveProductContext::class)->execute('What printers do you have?');
    expect(array_column($result['products'], 'id'))->toBe([$printer->id]);
});

test('a usable indexed answer returns without invoking semantic retrieval', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.qdrant.enabled' => true]);
    $product = Product::factory()->available()->create(['name' => 'Kingston Drive']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([$product->id]);
    $this->mock(SemanticCatalogCandidates::class)->shouldNotReceive('ids');
    expect(app(ResolveProductContext::class)->execute('Kingston')['products'][0]['id'])->toBe($product->id);
});

test('unresolved indexed and database searches can use enabled semantic retrieval', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.qdrant.enabled' => true]);
    $product = Product::factory()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))->available()->create(['name' => 'LAPTOP LENOVO IDEAPAD']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([]);
    $this->mock(SemanticCatalogCandidates::class)->shouldReceive('ids')->once()->with('portable study companion')->andReturn([$product->id]);
    $result = app(ResolveProductContext::class)->execute('portable study companion');
    expect(array_column($result['products'], 'id'))->toBe([$product->id]);
});

test('semantic fallback preserves requested brand and device type rather than substituting ink', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.qdrant.enabled' => true]);
    $category = Category::factory()->create(['name' => 'Printer']);
    $ink = Product::factory()->for($category)->available()->create(['name' => 'INK EPSON T664']);
    $wrongBrand = Product::factory()->for($category)->available()->create(['name' => 'PRINTER CANON G3010']);
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([]);
    $this->mock(SemanticCatalogCandidates::class)->shouldReceive('ids')->once()->andReturn([$ink->id, $wrongBrand->id]);
    expect(app(ResolveProductContext::class)->execute('Epson printer')['products'])->toBe([]);
});

test('web chatbot reaches semantic capabilities for a screened descriptive product request', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.qdrant.enabled' => true]);
    $product = Product::factory()->available()->create(['name' => 'LAPTOP LENOVO IDEAPAD']);
    ChatbotIntentAgent::fake([['outcome' => 'supported', 'category' => 'product', 'intent' => 'product_details', 'language' => 'en']])->preventStrayPrompts();
    $this->mock(CatalogSearch::class)->shouldReceive('matchingIds')->andReturn([]);
    $this->mock(SemanticCatalogCandidates::class)->shouldReceive('ids')->once()->andReturn([$product->id]);
    $this->postJson(route('chatbot.store'), ['message' => 'portable study companion'])
        ->assertOk()->assertJsonPath('presentation.actions.0.id', $product->id);
});

test('a recognized product category stays a product inquiry when only supplies exist', function () {
    Product::factory()->for(Category::factory()->create(['name' => 'Printer']))->available()->create(['name' => 'INK EPSON T664']);
    $this->postJson(route('chatbot.store'), ['message' => 'What printers do you have?'])
        ->assertOk()->assertJsonPath('message', "I couldn't find a matching product in the current Battlefront catalog. Please try the product name, brand, category, or tag.");
});

test('comparisons resolve named products through chatbot context without indexed discovery', function () {
    $first = Product::factory()->available()->create(['name' => 'Alpha']);
    $second = Product::factory()->available()->create(['name' => 'Beta']);
    $this->mock(CatalogSearch::class)->shouldNotReceive('matchingIds');
    $result = app(ResolveProductContext::class)->execute('compare Alpha vs Beta');
    expect(array_column($result['products'], 'id'))->toBe([$first->id, $second->id])
        ->and($result)->not->toHaveKey('search_query');
});

test('recommendation retrieval uses chatbot facts while preserving the requested device type', function () {
    $category = Category::factory()->create(['name' => 'Printer']);
    $printer = Product::factory()->for($category)->available()->create(['name' => 'PRINTER EPSON L3210']);
    Product::factory()->for($category)->available()->create(['name' => 'INK EPSON T664', 'is_featured' => true]);
    $this->mock(CatalogSearch::class)->shouldNotReceive('matchingIds');
    $result = app(ResolveProductContext::class)->execute('printer', semanticMessage: 'recommend a printer under PHP 10000');
    expect(array_column($result['products'], 'id'))->toBe([$printer->id])
        ->and($result)->not->toHaveKey('search_query');
});

test('presentation preserves complete reasoning and clarification instead of cutting at product names', function (string $question, array $extra, string $message) {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'message' => $message,
    ], [...$extra, 'products' => [[
        'id' => 7, 'name' => 'Example Laptop', 'price' => '2200.00',
        'inventory' => ['status' => 'in_stock', 'quantity' => 5],
    ]]], $question, null, 'en');

    expect($presentation['intro'])->toBe($message)
        ->and(array_column($presentation['products'], 'id'))->toBe(isset($extra['clarification']) ? [] : [7]);
})->with([
    'comparison' => ['Compare Example Laptop with another laptop', [], 'Example Laptop costs less. Performance evidence is unavailable.'],
    'recommendation' => ['Recommend a laptop', [], 'Consider Example Laptop. Verified performance specifications are unavailable.'],
    'compatibility' => ['Will these parts work?', ['compatibility' => ['status' => 'unknown']], 'Example Laptop: [unknown] Missing reviewed evidence.'],
    'clarification' => ['laptop', ['clarification' => 'Which product do you mean?'], 'Which product do you mean? Example Laptop or another model?'],
]);

test('reviewed regional stock listings keep the opening without repeating product facts', function () {
    $opening = 'Ania ang mga Biostar motherboard nga anaa kanamo sa Sagay.';
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product,
        'source' => 'gemini',
        'message' => $opening.' Mao kini ang BIOSTAR H610M Motherboard nga tag PHP 3,600.00 ug low stock (1 na lang ang nabilin), ug ang Biostar B450M Motherboard AM4 nga tag PHP 3,200.00 ug low stock (2 na lang ang nabilin).',
    ], ['products' => [
        ['id' => 1, 'name' => 'BIOSTAR H610M Motherboard', 'price' => '3600.00'],
        ['id' => 2, 'name' => 'Biostar B450M Motherboard AM4', 'price' => '3200.00'],
    ]], 'kanang biostar na mobo', null, 'ceb');

    expect($presentation['intro'])->toBe($opening)
        ->and(array_column($presentation['products'], 'id'))->toBe([1, 2])
        ->and($presentation['browse_label'])->toBe('Tan-awa ang mga produkto');
});

test('Cebuano motherboard follow-ups preserve one card per product when brand is changed and cleared', function () {
    config(['scout.driver' => 'null', 'ai_integration.enabled' => false, 'ai_integration.localization_enabled' => true]);
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    $category = Category::factory()->create(['name' => 'Motherboard']);
    $boards = collect(['Biostar H610M', 'Biostar B450M', 'Biostar A520M', 'MSI B550', 'Gigabyte B450M', 'Onda A68V'])
        ->map(fn (string $name): Product => Product::factory()->available()->for($category)->create([
            'name' => $name.' Motherboard',
            'brand' => explode(' ', $name)[0],
        ]));
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('naa pod motherboard sa Sagay?', null, null, 'cebuano-stock');
    $brand = $chat->respond('kanang biostar na mobo', null, $first['context_token'], 'cebuano-stock');
    $clear = collect($brand['presentation']['choices'])->firstWhere('label', 'Bisan unsang brand');
    expect($clear)->not->toBeNull($brand['message']);
    $latest = $chat->respond('Where is your store?', null, $brand['context_token'], 'cebuano-stock');
    $all = $chat->respond($clear['question'], null, $latest['context_token'], 'cebuano-stock', $brand['presentation']['choice_context']);

    foreach ([[$first, $boards], [$brand, $boards->take(3)], [$all, $boards]] as [$reply, $expected]) {
        $products = $reply['presentation']['products'];
        expect(collect($products)->pluck('id')->sort()->values()->all())->toBe($expected->pluck('id')->sort()->values()->all());
        expect($reply['presentation']['intro'])->not->toBeEmpty();
        foreach ($products as $product) {
            expect($product['labels']['view'])->toBe('Tan-awa ang produkto');
            expect($product['stock'])->toContain('Sagay');
        }
    }
    expect(collect($all['presentation']['choices'])->pluck('label')->all())->not->toContain('Bisan unsang brand');
});

test('listing intros never leave a dangling bullet or number before product cards', function (string $marker) {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product,
        'message' => 'Here are the matching products.

'.$marker.' Example Laptop - PHP 2,200.00.',
    ], ['products' => [[
        'id' => 7, 'name' => 'Example Laptop', 'price' => '2200.00',
        'inventory' => ['status' => 'in_stock'],
    ]]], 'laptop', null, 'en');

    expect($presentation['intro'])->toBe('Here are the matching products.')
        ->and($presentation['products'])->toHaveCount(1);
})->with(['-', '*', '1.', '1)']);

test('reviewed labeled product lists are rendered once as authoritative cards', function (string $language, string $nameLabel, string $priceLabel, string $stockLabel) {
    $message = "Matching RAM options:\n\n{$nameLabel}: Atlas RAM\n{$priceLabel}: PHP 900.00\n{$stockLabel}: 5 available\nLink: View Product\n\n"
        ."{$nameLabel}: Orion RAM\n{$priceLabel}: PHP 1,600.00\n{$stockLabel}: 3 available\nLink: View Product\n\nMemory generations differ; check your motherboard specifications.";
    $products = [
        ['id' => 7, 'name' => 'Atlas RAM', 'price' => '900.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 5]],
        ['id' => 8, 'name' => 'Orion RAM', 'price' => '1600.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 3]],
    ];

    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'message' => $message, 'source' => 'gemini',
    ], ['products' => $products], 'do you have RAM?', null, $language);

    expect($presentation['intro'])->toContain('Matching RAM options:', 'Memory generations differ')
        ->not->toContain($nameLabel.':', 'View Product', '900.00', '1,600.00');
    expect(array_column($presentation['products'], 'name'))->toBe(['Atlas RAM', 'Orion RAM']);
    $text = app(ChatbotPresentation::class)->plainText($presentation, $message);
    expect($text)->toContain("{$nameLabel}: Atlas RAM\n{$priceLabel}: PHP 900.00\n{$stockLabel}: ", '/products/7');
    expect(substr_count($text, $nameLabel.': Atlas RAM'))->toBe(1);
})->with([
    ['en', 'Product name', 'Price', 'Availability'],
    ['tl', 'Pangalan ng produkto', 'Presyo', 'Katayuan ng stock'],
    ['ceb', 'Ngalan sa produkto', 'Presyo', 'Kahimtang sa stock'],
    ['hil', 'Ngalan sang produkto', 'Presyo', 'Kahimtangan sang stock'],
]);

test('catalog fallback keeps a qualification and renders the same facts in API text', function () {
    $notice = 'Demo product for evaluation.';
    $message = "Product name: Atlas RAM\nPrice: PHP 900.00\nAvailability: unconfirmed\nLink: View Product\n{$notice}\n\nAtlas RAM requires a DDR4 motherboard.";
    $formatter = app(ChatbotPresentation::class);
    $presentation = $formatter->build([
        'category' => ChatbotQueryCategory::Product, 'message' => $message, 'source' => 'fallback',
    ], ['products' => [[
        'id' => 7, 'name' => 'Atlas RAM', 'price' => null, 'demo_notice' => $notice,
    ]]], 'RAM details', null, 'en');
    $presentation['facts'][] = ['label' => 'Your filters', 'value' => 'Sagay'];
    $presentation['heading'] = 'Memory';
    $text = $formatter->plainText([
        'sections' => [$presentation, ['heading' => 'Storage', 'intro' => 'No matching SSDs.']],
        'follow_up' => 'Would you like to adjust your budget?',
    ], $message);

    expect($text)->toBe("Memory:\n\nAtlas RAM requires a DDR4 motherboard.\n\nYour filters: Sagay\n\nProduct name: Atlas RAM\nPrice: Price unavailable\nAvailability: Stock is unconfirmed\nLink: Product page unavailable\n{$notice}\n\nStorage:\n\nNo matching SSDs.\n\nWould you like to adjust your budget?");
});

test('final product replies render repeated explanations and follow-up prompts only once', function () {
    $formatter = app(ChatbotPresentation::class);
    $explanation = 'Atlas RAM requires a DDR4 motherboard.';
    $prompt = 'Would you like to adjust your budget?';
    $next = 'Would you like to compare another product?';
    $presentation = $formatter->build([
        'category' => ChatbotQueryCategory::Product,
        'message' => "{$explanation}\n\n{$explanation}\n\n{$prompt}",
        'source' => 'gemini',
    ], ['products' => [[
        'id' => 7, 'name' => 'Atlas RAM', 'price' => '900.00',
    ]]], 'RAM details', null, 'en');

    $section = [...$presentation, 'heading' => 'Memory'];
    $reply = $formatter->finalize([
        'sections' => [$section, ['heading' => 'Storage', 'intro' => 'No matching SSDs.']],
        'follow_up' => "{$prompt}\n\n{$next}\n\n{$next}",
    ], 'en');

    expect($reply['sections'][0]['intro'])->toBe("{$explanation}\n\n{$prompt}")
        ->and($reply['follow_up'])->toBe($next);
    $text = $formatter->plainText($reply, '');
    expect(substr_count($text, $explanation))->toBe(1)
        ->and(substr_count($text, $prompt))->toBe(1)
        ->and(substr_count($text, $next))->toBe(1);
});

test('product sections remove standalone stock evidence already displayed by their cards', function (string $language, string $status, string $quantityLabel, string $inventoryStatus, int $quantity) {
    config(['ai_integration.localization_enabled' => true]);
    $formatter = app(ChatbotPresentation::class);
    $stockEvidence = "{$status}.\n{$quantityLabel}: {$quantity}.";
    $distinctContent = "{$status}. Confirm motherboard compatibility before buying.";
    $intro = "Here are the matching options.\n\n{$stockEvidence}\n\n{$distinctContent}";
    $section = $formatter->build([
        'category' => ChatbotQueryCategory::Product, 'message' => $intro, 'source' => 'gemini',
    ], ['products' => [
        ['id' => 7, 'name' => 'Atlas CPU', 'price' => '900.00', 'inventory' => ['status' => $inventoryStatus, 'quantity' => $quantity]],
        ['id' => 8, 'name' => 'Orion CPU', 'price' => '1600.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 30]],
    ]], 'do you have CPUs?', null, $language);

    $reply = $formatter->finalize(['sections' => [$section]], $language);

    expect($reply['sections'][0]['intro'])->toBe("Here are the matching options.\n\n{$distinctContent}")
        ->and($reply['sections'][0]['products'][0]['stock'])->toStartWith("{$status} — {$quantity}")
        ->and($formatter->plainText($reply, ''))->not->toContain($quantityLabel.':');
})->with([
    ['en', 'In stock at Sagay', 'Available quantity', 'in_stock', 17],
    ['ceb', 'Gamay na lang ang stock sa Sagay', 'Kadaghanon nga available', 'low_stock', 1],
    ['tl', 'Walang stock sa Sagay', 'Bilang na available', 'out_of_stock', 0],
    ['hil', 'May stock sa Sagay', 'Kadamuon nga available', 'in_stock', 42],
]);

test('plain factual model listings do not repeat cards while explanations remain', function (string $listing) {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini',
        'message' => "Yes, we have RAM in stock at Sagay:\n\n".$listing."\n\nAtlas RAM uses DDR4; check your motherboard specifications.",
    ], ['products' => [[
        'id' => 7, 'name' => 'Atlas RAM', 'price' => '900.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 5],
    ]]], 'do you have RAM?', null, 'en');

    expect($presentation['intro'])->toBe("Yes, we have RAM in stock at Sagay:\n\nAtlas RAM uses DDR4; check your motherboard specifications.");
    expect($presentation['products'][0]['price'])->toBe('900.00');
})->with([
    'Atlas RAM is priced at PHP 900.00 with 5 units available.',
    'Atlas RAM — PHP 900.00. In stock at Sagay.',
    'PHP 900.00 ang presyo sang Atlas RAM.',
]);

test('router stock prose and labeled fields tolerate spacing without duplicating authoritative cards', function (string $listing) {
    config(['ai_integration.localization_enabled' => true]);
    $name = 'NETIS WF2409E 300Mbps Wireless Router 300mbps 3*5dBi ANTENNA';
    $intro = 'Ari ang mga available nga router kag ang ila stock sa Sagay:';
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini', 'message' => $intro."\n\n".$listing,
    ], ['products' => [[
        'id' => 7, 'name' => $name, 'price' => '450.00', 'inventory' => ['status' => 'in_stock', 'quantity' => 20],
    ]]], 'router', null, 'hil');

    expect($presentation['intro'])->toBe($intro);
    expect($presentation['products'][0])->toMatchArray(['name' => $name, 'price' => '450.00', 'stock' => 'May stock sa Sagay — 20 ang available']);
})->with([
    'NETIS WF2409E  300Mbps Wireless Router 300mbps 3*5dBi ANTENNA — PHP 450.00, may yara 20 ka stock.',
    "Product name: NETIS WF2409E  300Mbps Wireless Router 300mbps 3*5dBi ANTENNA\nPrice: PHP 450.00\nAvailability: , may yara 20 ka stock\nLink: View Product",
    "- **Product name:** NETIS WF2409E  300Mbps Wireless Router 300mbps 3*5dBi ANTENNA\n- **Price:** PHP 450.00\n- **Availability:** , may yara 20 ka stock\n- **Link:** View Product",
]);

test('support and error presentation preserves approved reply text', function (ChatbotQueryCategory $category, string $message, string $kind) {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => $category, 'message' => $message,
    ], [], '', null, 'en');

    expect($presentation['intro'])->toBe($message)
        ->and($presentation['products'])->toBe([])
        ->and($presentation['facts'])->toBe([]);
    if ($kind !== '') {
        expect(array_column($presentation['actions'], 'kind'))->toBe([$kind]);
    } else {
        expect($presentation['actions'])->toBe([]);
    }
})->with([
    'faq' => [ChatbotQueryCategory::Faq, 'Pickup is available.

Follow the checkout instructions.', ''],
    'store' => [ChatbotQueryCategory::Store, 'Sagay branch.

Published hours are unavailable.', 'branches'],
    'private' => [ChatbotQueryCategory::Order, 'Please sign in to check your order.', 'login'],
    'unsupported' => [ChatbotQueryCategory::Unsupported, 'Please ask a Battlefront question.', 'catalog'],
    'timeout' => [ChatbotQueryCategory::Product, 'The chatbot took too long to respond. Please try again.', 'catalog'],
    'empty catalog' => [ChatbotQueryCategory::Product, 'No matching products were found.', 'catalog'],
]);

test('specific short catalog searches exclude products which only mention the requested type', function (string $question, string $categoryName, string $name, string $distractor, string $otherCategory) {
    config(['scout.driver' => 'null']);
    $category = Category::factory()->create(['name' => $categoryName]);
    $match = Product::factory()->available()->for($category)->create(['name' => $name]);
    $wrongCategory = $otherCategory === $categoryName ? $category : Category::factory()->create(['name' => $otherCategory]);
    Product::factory()->available()->for($wrongCategory)->create(['name' => $distractor, 'description' => $name, 'is_featured' => true]);

    $reply = app(ChatbotConversation::class)->respond($question, null, null, 'literal-type');

    expect($reply['presentation']['sections'] ?? [])->toBe([]);
    expect(array_column($reply['presentation']['products'], 'id'))->toBe([$match->id]);
})->with([
    'laptop RAM' => ['laptop ram', 'RAM', 'ADATA DDR5 16GB SO-DIMM', 'Atlas desktop DDR5 RAM', 'RAM'],
    'reversed laptop RAM' => ['ram laptop', 'RAM', 'ADATA laptop RAM 16GB', 'Laptop Dell with 16GB RAM', 'Laptops & Desktops'],
    'charger' => ['charger?', 'Power Accessories', 'CHARGER FOR LAPTOP ASUS', 'MINI GENDER CHANGER', 'Power Accessories'],
    'coin' => ['coin', 'Vending & Coin-Op Machine Parts', 'COINSLOT ALLAN 1239', 'ALLAN WATER TIMER', 'Vending & Coin-Op Machine Parts'],
    'blower' => ['may ara kamo blower?', 'Cleaning & Maintenance Supplies', 'ELECTRIC BLOWER 800W', 'CPU CASE DAREU WITH BLOWER', 'PC Case'],
    'Wi-Fi' => ['wifi?', 'Networking', 'Comfast Wi-Fi Dongle', 'USB CABLE WIFI TO POWERBANK', 'Networking'],
    'motherboard bundle' => ['motherboard bundle', 'Bundles & Packages', 'BUNDLE AMD PROCESSOR AND KEYTECH MOTHERBOARD', 'Keyboard and Mouse Bundle', 'Bundles & Packages'],
    'mouse pad' => ['mouse pad', 'Peripherals', 'Atlas Mouse Pad', 'Atlas Gaming Mouse', 'Peripherals'],
    'gender changer remains separate' => ['gender changer', 'Power Accessories', 'MINI GENDER CHANGER', 'CHARGER FOR LAPTOP ASUS', 'Power Accessories'],
]);

test('brand product requests find the same available products as a bare brand', function (string $endpoint, bool $modelLed) {
    config([
        'scout.driver' => 'null',
        'ai_integration.enabled' => $modelLed,
        'ai_integration.model_led' => $modelLed,
    ]);
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $keyboard = Product::factory()->available()->for($peripherals)->create(['name' => 'Gaming Keyboard HP K300', 'brand' => 'HP']);
    $mouse = Product::factory()->available()->for($peripherals)->create(['name' => 'Gaming Mouse HP M160', 'brand' => 'HP']);
    Product::factory()->for($peripherals)->create(['name' => 'Gaming Mouse HP M200', 'brand' => 'HP']);
    Product::factory()->available()->for($peripherals)->create(['name' => 'Gaming Mouse Dell MS116', 'brand' => 'Dell']);

    $prefix = $endpoint === '/chatbot' ? '' : 'data.';
    if ($prefix === '') {
        $this->withSession([])->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }
    $token = null;
    foreach ([
        ['do you have hp products?', [$keyboard->id, $mouse->id]],
        ['i believe do you have hp products', [$keyboard->id, $mouse->id]],
        ['hp', [$keyboard->id, $mouse->id]],
        ['HP keyboard', [$keyboard->id]],
        ['Hp products', [$keyboard->id, $mouse->id]],
    ] as [$message, $expectedIds]) {
        $reply = $this->postJson($endpoint, ['message' => $message, 'context_token' => $token])->assertOk();
        expect(array_column($reply->json($prefix.'presentation.products'), 'id'))->toEqualCanonicalizing($expectedIds, $message);
        $token = $reply->json($prefix.'context_token');
        expect($token)->toBeString();
    }
})->with([
    'web' => ['/chatbot', false],
    'mobile' => ['/api/v1/chatbot', false],
    'model-led fallback' => ['/chatbot', true],
]);

test('brand-only results omit the reset that would broaden the search to the entire catalog', function () {
    $presentation = app(ChatbotPresentation::class)->build([
        'category' => ChatbotQueryCategory::Product, 'message' => 'Here are the matches.',
    ], ['selection_constraints' => ['brand' => 'HP', 'search_query' => 'HP', 'category_key' => 'other']], 'HP?', null, 'en');

    expect($presentation['choices'])->toBe([]);
});
