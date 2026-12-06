<?php

use App\Ai\Agents\ChatbotMultipartUnderstandingAgent;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Inventory;
use App\Models\Product;
use App\Repositories\Catalog\CatalogSearchIntent;
use App\Repositories\Catalog\ProductCatalogRepository;
use App\Services\Chatbot\ChatbotCatalogSelection;
use App\Services\Chatbot\ChatbotConversation;
use App\Services\Chatbot\ChatbotConversationToken;
use App\Services\Chatbot\ChatbotMultipartResponse;
use App\Services\Chatbot\ModelLedChatbot;
use Illuminate\Support\Facades\Http;

test('ambiguous CPU asks before search and the original budget follows the selected type', function (bool $mobile) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $desktops = Category::factory()->create(['name' => 'Laptops & Desktops']);
    $desktop = Product::factory()->available()->for($desktops)->create(['name' => 'CPU SURPLUS HP EliteDesk SFF', 'price' => 4000, 'discount_price' => null]);
    $mini = Product::factory()->available()->for($desktops)->create(['name' => 'MINI PC Dell D10U', 'price' => 4500, 'discount_price' => null]);
    $allInOne = Product::factory()->available()->for($desktops)->create(['name' => 'ALL-IN-ONE PC Atlas', 'price' => 4500, 'discount_price' => null]);
    Product::factory()->available()->for($desktops)->create(['name' => 'CPU SURPLUS Orion', 'price' => 5000, 'discount_price' => null]);
    Product::factory()->available()->for(Category::factory()->create(['name' => 'Processor']))->create(['name' => 'AMD Processor', 'price' => 2000]);
    $path = $mobile ? '/api/v1/chatbot' : '/chatbot';
    $prefix = $mobile ? 'data.' : '';
    if (! $mobile) {
        $this->withSession([])->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }
    $reply = $this->postJson($path, ['message' => 'Do you also have CPU under PHP 5000?'])->assertOk()
        ->assertJsonPath($prefix.'presentation.clarification', true);
    $payload = $mobile
        ? ['message' => 'Desktop system unit', 'choice_token' => $reply->json($prefix.'presentation.choice_context')]
        : ['message' => 'system unit', 'context_token' => $reply->json($prefix.'context_token')];
    $selected = $this->postJson($path, $payload)->assertOk();

    expect(array_column($selected->json($prefix.'presentation.products'), 'id'))->toBe([$desktop->id]);
    expect(app(ProductCatalogRepository::class)->chatbotSemanticMatches([$mini->id, $allInOne->id, $desktop->id], 'system unit')->modelKeys())
        ->toBe([$desktop->id]);
    Http::assertNothingSent();
})->with([false, true]);

test('a processor choice and explicit processor wording return chips after browsing other products', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $monitor = Product::factory()->available()->for(Category::factory()->create(['name' => 'Monitor']))->create(['name' => 'Atlas Monitor']);
    $ram = Product::factory()->available()->for(Category::factory()->create(['name' => 'RAM']))->create(['name' => 'Atlas RAM']);
    $processor = Product::factory()->available()->for(Category::factory()->create(['name' => 'Processor']))->create(['name' => 'Atlas Processor']);
    $desktop = Product::factory()->available()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))
        ->create(['name' => 'CPU Surplus Atlas Desktop']);
    $chat = app(ChatbotConversation::class);

    $opening = $chat->respond('Hi, do you have monitor and RAM right now?', null, null, 'processor-transcript');
    $sections = $opening['presentation']['sections'];
    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $sections))->toBe([[$monitor->id], [$ram->id]]);
    expect(array_map(fn (array $section): string => collect($section['actions'])->firstWhere('kind', 'catalog')['label'], $sections))
        ->toBe(['Browse Monitors', 'Browse RAM']);
    expect(array_column($opening['presentation']['actions'], 'kind'))->not->toContain('catalog');

    $question = $chat->respond('Do you also have CPU?', null, $opening['context_token'], 'processor-transcript');
    expect($question['presentation']['clarification'])->toBeTrue();
    expect(array_column($question['presentation']['choices'], 'question'))->toBe(['Processor', 'Desktop system unit']);
    expect($question['presentation']['actions'])->toBe([]);
    $system = $chat->respond('System unit', null, $question['context_token'], 'processor-transcript');
    expect(array_column($system['presentation']['products'], 'id'))->toBe([$desktop->id]);
    $processorQuestion = $chat->respond('Do you have processor?', null, $system['context_token'], 'processor-transcript');
    expect(array_column($processorQuestion['presentation']['products'], 'id'))->toBe([$processor->id]);
    expect($processorQuestion['presentation']['clarification'])->toBeFalse();

    foreach (['processor', 'processor chip'] as $wording) {
        $reply = $chat->respond($wording, null, $question['context_token'], 'processor-transcript');
        expect(array_column($reply['presentation']['products'], 'id'))->toBe([$processor->id]);
        expect($reply['presentation']['clarification'])->toBeFalse();
    }
    $fresh = $chat->respond('processor chip', null, null, 'processor-transcript');
    expect(array_column($fresh['presentation']['products'], 'id'))->toBe([$processor->id]);
    Http::assertNothingSent();
});

test('similar explicit catalog queries return the right inventory instead of payment guidance or unrelated devices', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $graphics = Product::factory()->available()->for(Category::factory()->create(['name' => 'Graphics Card']))->create(['name' => 'Atlas Graphics Card']);
    $security = Category::factory()->create(['name' => 'CCTV & Security']);
    $card = Product::factory()->available()->for($security)->create(['name' => 'SD CARD HIK-SEMI SURVEILLANCE']);
    $drive = Product::factory()->available()->for($security)->create(['name' => 'SURVEILLANCE HDD SEAGATE SKYHAWK']);
    $cooling = Category::factory()->create(['name' => 'Cooling Components']);
    $cooler = Product::factory()->available()->for($cooling)->create(['name' => 'CPU RADIATOR WATER-COOLING ASTROBEAT']);
    Product::factory()->available()->for($cooling)->create(['name' => 'CPU FAN KEYTECH']);
    Product::factory()->available()->for(Category::factory()->create(['name' => 'Storage']))->create(['name' => 'HDD WD BLUE']);

    foreach (['graphics card' => $graphics, 'memory card' => $card, 'surveillance hard drive' => $drive, 'liquid cooler' => $cooler] as $query => $product) {
        $reply = app(ChatbotConversation::class)->respond($query, null, null, 'collision-audit');
        expect(array_column($reply['presentation']['products'], 'id'))->toBe([$product->id]);
        expect($reply['message'])->not->toContain('Pickup orders support');
    }
    $payment = $this->postJson('/api/v1/chatbot', ['message' => 'Can I pay for a graphics card with a credit card?'])->assertOk();
    expect($payment->json('data.message'))->toContain('Pickup orders support');
    Http::assertNothingSent();
});

test('a compound CPU choice leaves the other catalog section answered', function () {
    $board = Product::factory()->available()->for(Category::factory()->create(['name' => 'Monitor']))->create(['name' => 'Atlas Monitor']);
    $processor = Product::factory()->available()->for(Category::factory()->create(['name' => 'Processor']))->create(['name' => 'Atlas Processor']);
    $first = $this->postJson('/api/v1/chatbot', ['message' => 'CPU and monitor'])->assertOk()
        ->assertJsonPath('data.presentation.sections.0.clarification', true)
        ->assertJsonPath('data.presentation.sections.1.products.0.id', $board->id);
    $notice = $this->postJson('/api/v1/chatbot', [
        'message' => 'Processor', 'choice_token' => $first->json('data.presentation.sections.0.choice_context'),
    ])->assertOk()->assertJsonCount(1, 'data.presentation.sections');
    $notice->assertJsonPath('data.presentation.sections.0.products.0.id', $processor->id);
});

test('AIO and Wi-Fi adapter queries exclude the adjacent types', function () {
    $desktop = Product::factory()->available()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))
        ->create(['name' => 'ALL-IN-ONE PC NVISION BAREBONE']);
    $cooler = Product::factory()->available()->for(Category::factory()->create(['name' => 'Cooling Components']))
        ->create(['name' => 'CPU RADIATOR WATER-COOLING ASTROBEAT']);
    $networking = Category::factory()->create(['name' => 'Networking']);
    $wifi = Product::factory()->available()->for($networking)->create(['name' => 'Comfast WiFi Dongle']);
    Product::factory()->available()->for($networking)->create(['name' => 'JINHUA Bluetooth Adapter']);
    Product::factory()->available()->for($networking)->create(['name' => 'Adaptor for modem 12V']);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('AIO?', null, null, 'hardware-types');
    expect($first['presentation']['clarification'])->toBeTrue();
    $pc = $chat->respond('All-in-one computer', null, $first['context_token'], 'hardware-types');
    expect(array_column($pc['presentation']['products'], 'id'))->toBe([$desktop->id]);
    $explicit = $chat->respond('all-in-one PC', null, null, 'hardware-types');
    expect(array_column($explicit['presentation']['products'], 'id'))->toBe([$desktop->id]);
    expect($pc['presentation']['products'][0]['notice'])->toContain('Confirm the missing parts');
    $liquid = $chat->respond('Liquid CPU cooler', null, $first['context_token'], 'hardware-types');
    expect(array_column($liquid['presentation']['products'], 'id'))->toBe([$cooler->id]);
    $adapter = $chat->respond('Wi-Fi adapter', null, null, 'hardware-types');
    expect(array_column($adapter['presentation']['products'], 'id'))->toBe([$wifi->id]);
});

test('a new two product request after RAM budget refinements searches both clauses independently', function (bool $mobile, string $question) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $memory = Category::factory()->create(['name' => 'RAM']);
    $ram = Product::factory()->available()->for($memory)->create(['name' => 'Atlas RAM', 'price' => 750, 'discount_price' => null]);
    $boundary = Product::factory()->available()->for($memory)->create(['name' => 'Orion RAM', 'price' => 900, 'discount_price' => null]);
    $board = Product::factory()->available()->for(Category::factory()->create(['name' => 'Motherboard']))
        ->create(['name' => 'Atlas Motherboard', 'price' => 2400, 'discount_price' => null]);
    $monitor = Product::factory()->available()->for(Category::factory()->create(['name' => 'Monitor']))
        ->create(['name' => 'Atlas Monitor', 'price' => 1900, 'discount_price' => null]);

    if (! $mobile) {
        $this->withSession([]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }
    $endpoint = $mobile ? '/api/v1/chatbot' : '/chatbot';
    $prefix = $mobile ? 'data.' : '';
    $token = null;
    $send = function (string $message) use (&$token, $endpoint, $prefix) {
        $response = $this->postJson($endpoint, ['message' => $message, 'context_token' => $token])->assertOk();
        $token = $response->json($prefix.'context_token');

        return $response;
    };
    $send('hey brother');
    $send('do you have ram right now?')->assertJsonCount(2, $prefix.'presentation.products');
    $send('what about under 500 only?')->assertJsonCount(0, $prefix.'presentation.products');
    $send('what about under 900 pesos?')->assertJsonCount(1, $prefix.'presentation.products')
        ->assertJsonPath($prefix.'presentation.products.0.id', $ram->id);
    expect(array_column($send('under 1k?')->json($prefix.'presentation.products'), 'id'))
        ->toEqualCanonicalizing([$ram->id, $boundary->id]);

    $this->travel(61)->seconds();
    $reply = $send($question);
    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $reply->json($prefix.'presentation.sections')))
        ->toBe([[$board->id], [$monitor->id]]);
    expect($reply->json($prefix.'message'))->not->toContain('Atlas RAM', 'PHP 1,000.00');
})->with([false, true])->with([
    'do you also have motherboard and monitor?',
    'do you have motherboard and monitor?',
    'Motherboard? Monitor?',
    'Motherboard. Monitor.',
]);

test('every registered category can be the first section of a catalog reply', function (string $name) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    $first = Product::factory()->available()->for(Category::factory()->create(['name' => $name]))->create([
        'name' => $name === 'Printer' ? 'PRINTER Atlas' : 'Atlas '.$name,
    ]);
    $otherCategory = $name === 'Monitor' ? 'RAM' : 'Monitor';
    $second = Product::factory()->available()->for(Category::factory()->create(['name' => $otherCategory]))
        ->create(['name' => 'Orion '.$otherCategory]);

    $result = app(ChatbotConversation::class)->respond("Do you also have {$name} and {$otherCategory}?", null, null, 'catalog-pair');

    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $result['presentation']['sections'] ?? []))
        ->toBe([[$first->id], [$second->id]]);
    Http::assertNothingSent();
})->with(fn () => CatalogSearchIntent::categoryNames());

test('a newly published category can be searched with another product category', function () {
    $custom = Category::factory()->create(['name' => 'Science & Education Equipment']);
    $tool = Product::factory()->available()->for($custom)->create(['name' => 'Atlas microscope']);
    $monitor = Product::factory()->available()->for(Category::factory()->create(['name' => 'Monitor']))
        ->create(['name' => 'Orion Monitor']);
    Product::factory()->available()->for($custom)->create(['name' => 'Hidden microscope', 'is_active' => false]);

    $result = app(ChatbotConversation::class)->respond('Can I also get Science & Education Equipment and a monitor?', null, null, 'custom-category');

    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $result['presentation']['sections'] ?? []))
        ->toBe([[$tool->id], [$monitor->id]]);
});

test('two exact products in one category keep distinct sections through an ordinal refinement', function (string $question) {
    $category = Category::factory()->create(['name' => 'Monitor']);
    $first = Product::factory()->available()->for($category)->create([
        'name' => 'Atlas R&D, Series A', 'price' => 1000, 'discount_price' => null,
    ]);
    $second = Product::factory()->available()->for($category)->create([
        'name' => 'Orion display', 'product_code' => 'ORN-4.2/B', 'price' => 2000, 'discount_price' => null,
    ]);
    $chatbot = app(ChatbotConversation::class);
    $reply = $chatbot->respond($question, null, null, 'exact-pair');
    $sections = $reply['presentation']['sections'] ?? [];
    expect(array_column($sections, 'heading'))->toBe([$first->name, $second->name]);
    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $sections))
        ->toBe([[$first->id], [$second->id]]);

    $updated = $chatbot->respond('second section under PHP 2500', null, $reply['context_token'], 'exact-pair');
    expect(array_column($updated['presentation']['sections'][0]['products'], 'id'))->toBe([$second->id]);
    $updated = $chatbot->respond('first section under PHP 1500', null, $updated['context_token'], 'exact-pair');
    expect(array_column($updated['presentation']['sections'][0]['products'], 'id'))->toBe([$first->id]);

    $second->inventory()->update(['quantity' => 0]);
    $updated = $chatbot->respond('second section stock?', null, $updated['context_token'], 'exact-pair');
    expect($updated['presentation']['sections'][0]['products'][0]['stock'])->toContain('Out of stock');
    expect($updated['presentation']['sections'][0]['products'][0]['link_available'])->toBeFalse();
    expect($updated['plain_message'])->toContain('Link: Product page unavailable')->not->toContain('/products/'.$second->id);
})->with(['Do you also have "Atlas R&D, Series A" and ORN-4.2/B?', '"Atlas R&D, Series A"? ORN-4.2/B?']);

test('a mobile multipart choice applies only to its original product section', function () {
    config(['scout.driver' => 'null']);
    $graphics = Category::factory()->create(['name' => 'Graphics Card']);
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $gpu = Product::factory()->available()->for($graphics)->create([
        'name' => 'Atlas GPU', 'price' => 4000, 'discount_price' => null,
    ]);
    $keyboards = collect([900, 1500])->map(fn (int $price): Product => Product::factory()->available()->for($peripherals)->create([
        'name' => "Pavo Wireless Keyboard $price", 'price' => $price, 'discount_price' => null,
    ]));

    $original = $this->postJson('/api/v1/chatbot', ['message' => 'Find a GPU under PHP 4500 and a wireless keyboard under PHP 1000.'])
        ->assertOk()->assertJsonPath('data.presentation.sections.0.products.0.id', $gpu->id)
        ->assertJsonPath('data.presentation.sections.1.products.0.id', $keyboards[0]->id);
    $section = $original->json('data.presentation.sections.1');

    $reply = $this->postJson('/api/v1/chatbot', [
        'message' => collect($section['choices'])->firstWhere('label', 'Any price')['question'],
        'context_token' => $original->json('data.context_token'),
        'choice_token' => $section['choice_context'],
    ])->assertOk()->assertJsonCount(2, 'data.presentation.products');

    expect(collect($reply->json('data.presentation.products'))->pluck('id')->sort()->values()->all())
        ->toBe($keyboards->pluck('id')->all());
});

test('a request to find two products applies each budget to its own catalog search', function (string $question) {
    $graphics = Category::factory()->create(['name' => 'Graphics Card']);
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $gpu = Product::factory()->available()->for($graphics)->create([
        'name' => 'Benchmark Atlas GPU', 'price' => 4000, 'discount_price' => null,
    ]);
    $keyboard = Product::factory()->available()->for($peripherals)->create([
        'name' => 'Benchmark Pavo Wireless Keyboard', 'price' => 900, 'discount_price' => null,
    ]);
    Product::factory()->available()->for($graphics)->create([
        'name' => 'Benchmark Premium GPU', 'price' => 8000, 'discount_price' => null,
    ]);

    $reply = app(ChatbotConversation::class)->respond($question, null, null, 'find-two-products');

    expect($reply['message'])->toContain($gpu->name, $keyboard->name)->not->toContain('Benchmark Premium GPU');
    expect(array_map(fn (array $section): array => array_column($section['products'], 'id'), $reply['presentation']['sections']))
        ->toBe([[$gpu->id], [$keyboard->id]]);
    Http::assertNothingSent();
})->with([
    'Find a GPU under PHP 4500 and a wireless keyboard under PHP 1000.',
    'Do you have a GPU under PHP 4,500? Also, show me a wireless keyboard under PHP 1,000.',
    'Show me a GPU under PHP 4500. Find a wireless keyboard under PHP 1000.',
    'Pangita ug GPU hangtod PHP 4500 ug wireless keyboard hangtod PHP 1000.',
    'Maghanap ng GPU na hanggang PHP 4500 at wireless keyboard na hanggang PHP 1000.',
    'Pangitaa ang GPU nga hasta PHP 4500 kag wireless keyboard nga hasta PHP 1000.',
]);

test('an increased budget can recover a product after an empty result', function (string $initialMessage, string $correction) {
    $gpu = Product::factory()->available()->for(Category::factory()->state(['name' => 'Graphics Card']))->create([
        'name' => 'Benchmark Atlas GPU', 'price' => 4000, 'discount_price' => null,
    ]);
    $chat = app(ChatbotConversation::class);
    $initial = $chat->respond($initialMessage, null, null, 'budget-recovery');
    $reply = $chat->respond($correction, null, $initial['context_token'], 'budget-recovery');

    expect($initial['presentation']['products'])->toBe([])
        ->and(array_column($reply['presentation']['products'], 'id'))->toBe([$gpu->id]);
})->with([
    ['Show a GPU under PHP 3000.', 'I can go up to PHP 4500 now.'],
    ['Maghanap ng GPU na hanggang PHP 3000.', 'Ay, hanggang PHP 4500 na pala ang budget ko.'],
    ['Pangita ug GPU hangtod PHP 3000.', 'Pwede diay hangtod PHP 4500 ang budget nako.'],
    ['Pangitaa ang GPU nga hasta PHP 3000.', 'Hasta PHP 4500 na gali ang akon budget.'],
]);

test('a Sagay stock follow-up uses the previously selected named product', function () {
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    $keyboard = Product::factory()->available()->for(Category::factory()->state(['name' => 'Peripherals']))->create([
        'name' => 'Benchmark Pavo Wireless Keyboard',
    ]);
    $chat = app(ChatbotConversation::class);
    $initial = $chat->respond('Show the Benchmark Pavo Wireless Keyboard.', null, null, 'named-stock-follow-up');
    $keyboard->inventory()->update(['quantity' => 0]);
    $reply = $chat->respond('Is that one in stock in Sagay?', null, $initial['context_token'], 'named-stock-follow-up');

    expect($reply['message'])->toContain($keyboard->name, 'Currently out of stock at Sagay.');
});

test('explicit peripheral searches exclude related devices and accessories', function () {
    $category = Category::factory()->create(['name' => 'Peripherals']);
    $products = collect([
        'Orbit Keyboard', 'Orbit Keyboard and Mouse Combo', 'Orbit Numeric Keypad',
        'Orbit Mouse', 'Orbit Mouse Pad', 'Orbit Keyboard Cover',
    ])->mapWithKeys(fn (string $name): array => [
        $name => Product::factory()->available()->for($category)->create([
            'name' => $name, 'price' => 500, 'description' => 'Works with a keyboard or mouse.',
        ])->id,
    ]);

    $reply = app(ChatbotConversation::class)->respond('Show me keyboards under PHP 600.', null, null, 'peripherals');
    expect($reply['message'])->toContain('Orbit Keyboard')->not->toContain('Orbit Keyboard and Mouse Combo', 'Orbit Numeric Keypad', 'Orbit Mouse');

    $catalog = app(ProductCatalogRepository::class);
    $ids = $products->values()->all();
    foreach ([
        'keyboard' => 'Orbit Keyboard', 'mouse' => 'Orbit Mouse', 'numeric keypad' => 'Orbit Numeric Keypad',
        'mouse pad' => 'Orbit Mouse Pad', 'keyboard cover' => 'Orbit Keyboard Cover',
        'keyboard and mouse combo' => 'Orbit Keyboard and Mouse Combo',
    ] as $query => $name) {
        expect($catalog->chatbotCandidates($query, ids: $ids)->modelKeys())->toBe([$products[$name]]);
    }
});

test('named Sagay stock questions distinguish confirmed zero stock from unknown inventory', function (bool $confirmed) {
    $sagay = config('battlefront.operational_branch_city');
    Branch::factory()->create(['city' => $sagay]);
    $product = Product::factory()->for(Category::factory()->state(['name' => 'Graphics Card']))->create(['name' => 'Benchmark Nova GPU']);
    if ($confirmed) {
        Inventory::factory()->for($product)->create(['quantity' => 0]);
    }

    $reply = app(ChatbotConversation::class)->respond('Is the Benchmark Nova GPU in stock at '.$sagay.'?', null, null, 'exact-stock');

    if ($confirmed) {
        expect($reply['message'])->toContain('Benchmark Nova GPU', 'Currently out of stock at Sagay.');
    } else {
        expect($reply['message'])->not->toContain('Currently out of stock at Sagay.');
    }
    Http::assertNothingSent();
})->with(['confirmed zero' => true, 'unknown inventory' => false]);

test('an available pa follow-up checks the named product again', function () {
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => 'Graphics Card']))->create(['name' => 'Benchmark Atlas GPU']);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('Naa moy Benchmark Atlas GPU?', null, null, 'regional-stock');
    $product->inventory()->update(['quantity' => 0]);

    $reply = $chat->respond('Available pa?', null, $first['context_token'], 'regional-stock');

    expect($reply['language'])->toBe('ceb');
    expect($reply['message'])->toContain('Benchmark Atlas GPU', 'Currently out of stock at Sagay.');
    Http::assertNothingSent();
});

test('short Hiligaynon availability wording starts a fresh keyboard search after compound requests', function (string $question) {
    config(['scout.driver' => 'null', 'ai_integration.localization_enabled' => true]);
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    foreach (['RAM' => 'Atlas RAM', 'Printer' => 'PRINTER Atlas A100'] as $category => $name) {
        Product::factory()->available()->for(Category::factory()->state(['name' => $category]))->create(['name' => $name]);
    }
    $keyboard = Product::factory()->available()->for(Category::factory()->state(['name' => 'Peripherals']))->create(['name' => 'Atlas Keyboard', 'price' => '900.00', 'discount_price' => null]);
    $chat = app(ChatbotConversation::class);
    $previous = $chat->respond('may ara kamo ram kag printer sa sagay?', null, null, 'keyboard-wording');

    $reply = $chat->respond($question, null, $previous['context_token'], 'keyboard-wording');

    expect(array_column($reply['presentation']['products'], 'id'))->toBe([$keyboard->id]);
    expect($reply['language'])->toBe('hil');
    expect($reply['presentation']['query'] ?? '')->not->toContain('kamo', 'may ');
    Http::assertNothingSent();
})->with(['may keyboard kamo sa sagay?', 'may keyboard kamo?', 'may ara kamo keyboard sa sagay?']);

test('printer and motherboard discovery shares Sagay without searching the location as a product term', function () {
    config(['battlefront.operational_branch_city' => 'Sagay']);
    Branch::factory()->create(['city' => 'Sagay']);
    $printer = Product::factory()->available()->for(Category::factory()->state(['name' => 'Printer']))->create(['name' => 'PRINTER CANON PIXMA E410']);
    $board = Product::factory()->available()->for(Category::factory()->state(['name' => 'Motherboard']))->create(['name' => 'MSI B550 Motherboard']);
    $parts = app(ChatbotMultipartResponse::class)->categoryList('do you have printer and motherboard in sagay?');
    expect($parts)->toHaveCount(2);
    foreach ($parts as $part) {
        expect($part['branch'])->toBe('Sagay');
        expect($part['search_query'])->not->toContain('sagay');
    }
    $reply = app(ChatbotConversation::class)->respond('do you have printer and motherboard in sagay?', null, null, 'sagay-compound');
    expect($reply['message'])->toContain($printer->name, $board->name, 'Product name:', 'Price:', 'Availability:');
    expect($reply['presentation']['sections'])->toHaveCount(2);
    Http::assertNothingSent();
});

test('shared branch locations do not turn any requested product section into an empty search', function (string $question, array $families) {
    config(['scout.driver' => 'null']);
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    $products = [];
    foreach (['RAM' => 'Atlas RAM', 'Monitor' => 'Atlas Monitor', 'Printer' => 'PRINTER Atlas A100', 'Networking' => 'Atlas Router'] as $category => $name) {
        $products[$category] = Product::factory()->available()->for(Category::factory()->state(['name' => $category]))->create(['name' => $name, 'price' => 1500, 'discount_price' => null]);
    }

    $reply = app(ChatbotConversation::class)->respond($question, null, null, 'shared-location');

    expect($reply['presentation']['sections'])->toHaveCount(2);
    foreach ($families as $index => $family) {
        expect(array_column($reply['presentation']['sections'][$index]['products'], 'id'))->toContain($products[$family]->id);
    }
    Http::assertNothingSent();
})->with([
    ['may ara kamo ram kag monitor sa sagay?', ['RAM', 'Monitor']],
    ['may ara kamo monitor kag ram sa sagay?', ['Monitor', 'RAM']],
    ['may ara kamo printer kag monitor sa sagay?', ['Printer', 'Monitor']],
    ['may ara kamo router kag monitor sa sagay?', ['Networking', 'Monitor']],
    ['meron kayong RAM at monitor sa Sagay?', ['RAM', 'Monitor']],
    ['naa moy RAM ug monitor sa Sagay?', ['RAM', 'Monitor']],
    ['Do you have RAM and monitor in Sagay?', ['RAM', 'Monitor']],
    ['Do you have RAM and monitor at the Sagay City branch?', ['RAM', 'Monitor']],
    ['may ara kamo RAM kag monitor diri sa Sagay City nga branch?', ['RAM', 'Monitor']],
    ['sa Sagay, may ara kamo RAM kag monitor?', ['RAM', 'Monitor']],
    ['RAM under PHP 2000 kag monitor under PHP 2000 sa Sagay', ['RAM', 'Monitor']],
    ['RAM kag monitor Sagay', ['RAM', 'Monitor']],
    ['Sagay RAM kag monitor', ['RAM', 'Monitor']],
]);

test('simple public catalog questions remain eligible for model led understanding', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.full_catalog_pipeline' => false]);
    expect(app(ModelLedChatbot::class)->eligible('Do you have motherboards?'))->toBeTrue();
});

test('current availability wording does not hide products in a branchless compound search', function (string $question, array $families) {
    config(['scout.driver' => 'null', 'ai_integration.localization_enabled' => true]);
    $names = ['Monitor' => 'Acer Monitor', 'Motherboard' => 'Biostar H610M Motherboard', 'RAM' => 'Kingston Fury RAM', 'Printer' => 'PRINTER CANON PIXMA E410'];
    $products = [];
    foreach ($families as $family) {
        $products[] = Product::factory()->available()->for(Category::factory()->state(['name' => $family]))->create(['name' => $names[$family]]);
    }

    $reply = app(ChatbotConversation::class)->respond($question, null, null, 'current-stock');

    expect($reply['presentation']['sections'])->toHaveCount(2);
    foreach ($products as $index => $product) {
        expect(array_column($reply['presentation']['sections'][$index]['products'], 'id'))->toBe([$product->id]);
    }
    Http::assertNothingSent();
})->with([
    'reported Tagalog wording' => ['meron kayo monitor at motherboard ngayon?', ['Monitor', 'Motherboard']],
    'reversed Tagalog categories' => ['meron kayo motherboard at monitor ngayon?', ['Motherboard', 'Monitor']],
    'Hiligaynon' => ['may ara kamo RAM kag printer subong?', ['RAM', 'Printer']],
    'Cebuano' => ['naa moy printer ug RAM karon?', ['Printer', 'RAM']],
    'English' => ['Do you have motherboard and monitor right now?', ['Motherboard', 'Monitor']],
    'English timing with a conjunction' => ['Do you have a motherboard and monitor at the moment?', ['Motherboard', 'Monitor']],
]);

test('model-led compound search retains a model filter when the interpreted query includes stock timing', function () {
    config(['scout.driver' => 'null', 'ai_integration.enabled' => true, 'ai_integration.model_led' => true,
        'ai_integration.multipart' => true, 'ai_integration.gemini.max_calls' => 1]);
    $monitor = Product::factory()->available()->for(Category::factory()->state(['name' => 'Monitor']))->create(['name' => 'Acer Monitor']);
    $category = Category::factory()->create(['name' => 'Motherboard']);
    $board = Product::factory()->available()->for($category)->create(['name' => 'Biostar H610M Motherboard']);
    Product::factory()->available()->for($category)->create(['name' => 'Biostar B450M Motherboard']);
    $parts = app(ChatbotMultipartResponse::class)->categoryList('monitor and motherboard');
    $parts[1]['search_query'] = 'H610M motherboard ngayon';
    ChatbotMultipartUnderstandingAgent::fake([[...$parts[0], 'parts' => $parts, 'parts_overflow' => false]])->preventStrayPrompts();

    $reply = app(ChatbotConversation::class)->respond('meron kayo monitor at H610M motherboard ngayon?', null, null, 'model-current-stock');

    expect($reply['presentation']['sections'])->toHaveCount(2);
    expect(array_column($reply['presentation']['sections'][0]['products'], 'id'))->toBe([$monitor->id]);
    expect(array_column($reply['presentation']['sections'][1]['products'], 'id'))->toBe([$board->id]);
    ChatbotMultipartUnderstandingAgent::assertPrompted(fn ($prompt): bool => str_contains($prompt->prompt, 'H610M'));
    Http::assertNothingSent();
});

test('local compound catalog requests return both categories without providers', function (string $question) {
    $ram = Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Kingston Fury RAM 16GB']);
    $board = Product::factory()->available()->for(Category::factory()->state(['name' => 'Motherboard']))->create(['name' => 'MSI B550 Motherboard']);
    $reply = app(ChatbotConversation::class)->respond($question, null, null, 'compound-test');
    expect($reply['message'])->toContain($ram->name, $board->name);
    expect($reply['presentation']['sections'])->toHaveCount(2);
    Http::assertNothingSent();
})->with(['may ara kamo ram kag motherboard?', 'Do you have RAM and motherboard?', 'price of RAM and motherboard']);

test('specific consumable keywords retain brand and product type in catalog selection', function () {
    $category = Category::factory()->create(['name' => 'Printer']);
    $ink = Product::factory()->available()->for($category)->create(['name' => 'Brother Ink Black Bottle', 'brand' => 'Brother']);
    Product::factory()->available()->for($category)->create(['name' => 'Epson Ink Bottle', 'brand' => 'Epson']);
    Product::factory()->available()->for($category)->create(['name' => 'Brother Printer DCP', 'brand' => 'Brother']);
    $result = app(ChatbotCatalogSelection::class)->select('Brother ink', ['intent' => 'discovery', 'category_key' => 'printer', 'search_query' => 'Brother ink', 'product_mentions' => [], 'attributes' => [], 'maximum_php' => null, 'excluded_brands' => [], 'brand' => '', 'capacity' => '', 'use_case' => '', 'reference' => 'new', 'position' => 0]);
    expect(array_column($result['products'], 'id'))->toBe([$ink->id]);
    $reply = app(ChatbotConversation::class)->respond('may ara kamo Brother ink?', null, null, 'ink-test');
    expect($reply['message'])->toContain($ink->name)->not->toContain('Epson Ink Bottle', 'Brother Printer DCP');
    Http::assertNothingSent();
});

test('shared local branch cleanup preserves each sections brand budget and live stock filters', function () {
    config(['scout.driver' => 'null']);
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    $ramCategory = Category::factory()->create(['name' => 'RAM']);
    $monitorCategory = Category::factory()->create(['name' => 'Monitor']);
    $ram = Product::factory()->available()->for($ramCategory)->create(['name' => 'Kingston RAM A100', 'brand' => 'Kingston', 'price' => 1500, 'discount_price' => null]);
    $monitor = Product::factory()->available()->for($monitorCategory)->create(['name' => 'Acer Monitor A100', 'brand' => 'Acer', 'price' => 2500, 'discount_price' => null]);
    Product::factory()->available()->for($ramCategory)->create(['name' => 'Kingston RAM A200', 'brand' => 'Kingston', 'price' => 2000, 'discount_price' => null]);
    Product::factory()->available()->for($ramCategory)->create(['name' => 'Corsair RAM A100', 'brand' => 'Corsair', 'price' => 1000, 'discount_price' => null]);
    Product::factory()->available()->for($monitorCategory)->create(['name' => 'Acer Monitor A200', 'brand' => 'Acer', 'price' => 4000, 'discount_price' => null]);
    Product::factory()->available()->for($monitorCategory)->create(['name' => 'Asus Monitor A100', 'brand' => 'Asus', 'price' => 2000, 'discount_price' => null]);
    $unavailable = Product::factory()->available()->for($monitorCategory)->create(['name' => 'Acer Monitor A300', 'brand' => 'Acer', 'price' => 1500, 'discount_price' => null]);
    $unavailable->inventory()->update(['quantity' => 0]);

    $reply = app(ChatbotConversation::class)->respond('Kingston RAM under PHP 2000 kag Acer monitor under PHP 3000 sa Sagay', null, null, 'branch-filters');

    expect(array_column($reply['presentation']['sections'][0]['products'], 'id'))->toBe([$ram->id]);
    expect(array_column($reply['presentation']['sections'][1]['products'], 'id'))->toBe([$monitor->id]);
    Http::assertNothingSent();
});

test('structured branch requests do not put exclusions and price words back into catalog matching', function () {
    config(['scout.driver' => 'null']);
    Branch::factory()->create(['city' => config('battlefront.operational_branch_city')]);
    $category = Category::factory()->create(['name' => 'Monitor']);
    $match = Product::factory()->available()->for($category)->create(['name' => 'Acer Monitor A100', 'brand' => 'Acer', 'price' => 2500, 'discount_price' => null]);
    Product::factory()->available()->for($category)->create(['name' => 'Asus Monitor A100', 'brand' => 'Asus', 'price' => 2000, 'discount_price' => null]);
    $intent = app(ChatbotMultipartResponse::class)->categoryList('RAM and monitor')[1];
    $intent = [...$intent, 'search_query' => 'monitor not Asus under PHP 3000 sa Sagay', 'excluded_brands' => ['Asus'], 'branch' => 'Sagay'];

    $context = app(ChatbotCatalogSelection::class)->select($intent['search_query'], $intent);

    expect(array_column($context['products'], 'id'))->toBe([$match->id]);
    Http::assertNothingSent();
});

function compoundCatalogFixture(): array
{
    $memory = Category::factory()->create(['name' => 'RAM']);
    $board = Category::factory()->create(['name' => 'Motherboard']);

    return [
        Product::factory()->available()->for($memory)->create(['name' => 'Kingston Fury RAM 16GB', 'brand' => 'Kingston', 'price' => 1500, 'discount_price' => null]),
        Product::factory()->available()->for($memory)->create(['name' => 'Kingston Fury RAM 32GB', 'brand' => 'Kingston', 'price' => 4500, 'discount_price' => null]),
        Product::factory()->available()->for($board)->create(['name' => 'MSI B550 Motherboard', 'brand' => 'MSI', 'price' => 3000, 'discount_price' => null]),
        Product::factory()->available()->for($board)->create(['name' => 'MSI X870 Motherboard', 'brand' => 'MSI', 'price' => 7000, 'discount_price' => null]),
    ];
}

test('an ordinal follow up resolves within its section and refreshes the selected product', function () {
    $products = compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('RAM and motherboard', null, null, 'ordinal-section');
    $sections = $first['presentation']['sections'];
    $selected = $sections[0]['products'][1]['id'];
    $product = Product::findOrFail($selected);
    $product->update(['price' => 4321, 'discount_price' => null]);
    $reply = $chat->respond('price of the second RAM', null, $first['context_token'], 'ordinal-section');
    expect($reply['presentation']['sections'][0]['products'])->toHaveCount(1);
    expect($reply['presentation']['sections'][0]['products'][0]['id'])->toBe($selected);
    expect($reply['message'])->toContain('4,321.00')->not->toContain($products[2]->name);
    Http::assertNothingSent();
});

test('compound section follow ups preserve separate constraints and requery current stock', function (bool $modelLed) {
    config(['ai_integration.enabled' => $modelLed, 'ai_integration.model_led' => $modelLed, 'ai_integration.multipart' => $modelLed]);
    $products = compoundCatalogFixture();
    $parts = app(ChatbotMultipartResponse::class)->categoryList('RAM under PHP 2000 and motherboard under PHP 5000');
    ChatbotMultipartUnderstandingAgent::fake([[...$parts[0], 'parts' => $parts, 'parts_overflow' => false]])->preventStrayPrompts();
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('RAM under PHP 2000 and motherboard under PHP 5000', null, null, 'compound-state');
    expect($first['message'])->toContain($products[0]->name, $products[2]->name)->not->toContain($products[1]->name, $products[3]->name);
    $second = $chat->respond('RAM under PHP 5000', null, $first['context_token'], 'compound-state');
    expect($second['message'])->toContain($products[0]->name, $products[1]->name)->not->toContain($products[2]->name);
    $products[2]->inventory()->update(['quantity' => 0]);
    $third = $chat->respond('motherboard under PHP 8000', null, $second['context_token'], 'compound-state');
    expect($third['message'])->toContain($products[3]->name)->not->toContain($products[2]->name, $products[1]->name);
    Http::assertNothingSent();
})->with([false, true]);

test('ambiguous trailing budgets clarify and resume for both or one section', function (string $answer, bool $both) {
    $products = compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('RAM and motherboard under PHP 2000', null, null, 'shared-budget');
    expect($first['message'])->toContain('both product types');
    $second = $chat->respond($answer, null, $first['context_token'], 'shared-budget');
    expect($second['message'])->toContain($products[0]->name)->not->toContain($products[3]->name);
    if ($both) {
        expect($second['message'])->not->toContain($products[2]->name, $products[1]->name);
    } else {
        expect($second['message'])->toContain($products[1]->name)->not->toContain($products[2]->name);
    }
})->with([['both', true], ['motherboard only', false]]);

test('explicit shared budgets apply to both sections without clarification', function () {
    $products = compoundCatalogFixture();
    $reply = app(ChatbotConversation::class)->respond('RAM and motherboard both under PHP 5000', null, null, 'shared-explicit');
    expect($reply['message'])->toContain($products[0]->name, $products[1]->name, $products[2]->name)->not->toContain($products[3]->name);
});

test('anonymous compound refinements ask for a section and retain the pending budget', function () {
    $products = compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('RAM and motherboard', null, null, 'anonymous-refine');
    $second = $chat->respond('under PHP 2000', null, $first['context_token'], 'anonymous-refine');
    expect($second['message'])->toContain('Which product section');
    $third = $chat->respond('RAM', null, $second['context_token'], 'anonymous-refine');
    expect($third['message'])->toContain($products[0]->name)->not->toContain($products[1]->name, $products[2]->name);
});

test('three local requests ask to narrow without returning partial results', function (bool $modelLed) {
    config(['ai_integration.enabled' => $modelLed, 'ai_integration.model_led' => $modelLed, 'ai_integration.multipart' => $modelLed]);
    compoundCatalogFixture();
    $reply = app(ChatbotConversation::class)->respond('RAM and motherboard and monitor', null, null, 'overflow');
    expect($reply['presentation']['clarification'])->toBeTrue();
    expect($reply['message'])->toContain('up to two separate requests');
    expect($reply['presentation']['products'])->toBe([]);
    Http::assertNothingSent();
})->with([false, true]);

test('explicit shared brands filter both product sections', function () {
    $products = compoundCatalogFixture();
    $products[2]->update(['brand' => 'Kingston', 'name' => 'Kingston Motherboard']);
    $reply = app(ChatbotConversation::class)->respond('RAM and motherboard both Kingston', null, null, 'brand-shared');
    expect($reply['message'])->toContain($products[0]->name, $products[2]->name)->not->toContain($products[3]->name);
});

test('price ranges inside a compound product request are not split into extra products', function () {
    $products = compoundCatalogFixture();
    $reply = app(ChatbotConversation::class)->respond('RAM between PHP 1000 and PHP 2000 and motherboard', null, null, 'range-compound');
    expect($reply['message'])->toContain($products[0]->name, $products[2]->name)->not->toContain($products[1]->name);
    expect($reply['presentation']['sections'])->toHaveCount(2);
});

test('compound context is rejected for another identity or after expiry', function () {
    compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM and motherboard', null, null, 'identity-a');
    $tokens = app(ChatbotConversationToken::class);
    expect($tokens->decode($reply['context_token'], 'identity-b:guest'))->toBe([]);
    $this->travel(16)->minutes();
    expect($tokens->decode($reply['context_token'], 'identity-a:guest'))->toBe([]);
});

test('repeated refinements of one section preserve the other section budget', function () {
    $products = compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM under PHP 2000 and motherboard under PHP 5000', null, null, 'repeat-section');
    foreach (['RAM under PHP 5000', 'RAM under PHP 2000'] as $message) {
        $reply = $chat->respond($message, null, $reply['context_token'], 'repeat-section');
    }
    $reply = $chat->respond('motherboard price', null, $reply['context_token'], 'repeat-section');
    expect($reply['message'])->toContain($products[2]->name)->not->toContain($products[3]->name);
});

test('anonymous capacity and budget removal refinements survive section clarification', function () {
    $products = compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM under PHP 2000 and motherboard under PHP 5000', null, null, 'pending-modifiers');
    $reply = $chat->respond('no budget', null, $reply['context_token'], 'pending-modifiers');
    expect($reply['message'])->toContain('Which product section');
    $reply = $chat->respond('RAM', null, $reply['context_token'], 'pending-modifiers');
    expect($reply['message'])->toContain($products[0]->name, $products[1]->name);
    $reply = $chat->respond('32GB', null, $reply['context_token'], 'pending-modifiers');
    expect($reply['message'])->toContain('Which product section');
    $reply = $chat->respond('RAM', null, $reply['context_token'], 'pending-modifiers');
    expect($reply['message'])->toContain($products[1]->name)->not->toContain($products[0]->name);
});

test('a new product topic clears old compound refinements', function () {
    compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM and motherboard', null, null, 'new-topic');
    $reply = $chat->respond('monitor', null, $reply['context_token'], 'new-topic');
    $state = app(ChatbotConversationToken::class)->decode($reply['context_token'], 'new-topic:guest');
    expect($state)->not->toHaveKey('multipart_sections');
});

test('named section brand changes preserve its budget and do not reuse old brand keywords', function () {
    $products = compoundCatalogFixture();
    $category = $products[0]->category;
    $corsair = Product::factory()->available()->for($category)->create(['name' => 'Corsair RAM 16GB', 'brand' => 'Corsair', 'price' => 1800, 'discount_price' => null]);
    Product::factory()->available()->for($category)->create(['name' => 'Corsair RAM Expensive', 'brand' => 'Corsair', 'price' => 6000, 'discount_price' => null]);
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('Kingston RAM under PHP 2000 and MSI motherboard under PHP 5000', null, null, 'brand-refine');
    $reply = $chat->respond('Corsair RAM instead', null, $reply['context_token'], 'brand-refine');
    expect($reply['message'])->toContain($corsair->name)->not->toContain($products[0]->name, 'Corsair RAM Expensive');
    $reply = $chat->respond('RAM any brand', null, $reply['context_token'], 'brand-refine');
    expect($reply['message'])->toContain($corsair->name, $products[0]->name)->not->toContain($products[1]->name);
});

test('branch questions escape compound product state and pending section clarification', function (string $question, bool $pending) {
    compoundCatalogFixture();
    Branch::factory()->create(['name' => 'Battlefront Sagay', 'city' => 'Sagay City', 'address' => 'Published Sagay address']);
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM and motherboard', null, null, 'branch-topic');
    if ($pending) {
        $reply = $chat->respond('under PHP 2000', null, $reply['context_token'], 'branch-topic');
        expect($reply['message'])->toContain('Which product section');
    }

    $reply = $chat->respond($question, null, $reply['context_token'], 'branch-topic');

    expect($reply['message'])->toContain('Sagay', str_contains($question, 'hours') ? '8:00 AM' : 'Published Sagay address')->not->toContain('Which product section');
    expect($reply['presentation']['products'])->toBe([]);
    expect(array_column($reply['presentation']['actions'], 'kind'))->toContain('branches');
    $state = app(ChatbotConversationToken::class)->decode($reply['context_token'], 'branch-topic:guest');
    expect($state)->not->toHaveKeys(['multipart_sections', 'pending_section', 'pending_compound']);
    $again = $chat->respond('branch in sagay?', null, $reply['context_token'], 'branch-topic');
    expect($again['message'])->toContain('Published Sagay address')->not->toContain('Which product section');
    Http::assertNothingSent();
})->with(['may ara branch sa sagay?', 'branch in sagay?', 'Do you have a branch in Sagay?', 'What are your Sagay opening hours?'])->with([false, true]);

test('new support topics do not inherit a pending product section', function (string $question, array $actions) {
    compoundCatalogFixture();
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM and motherboard', null, null, 'support-topic');
    $reply = $chat->respond('under PHP 2000', null, $reply['context_token'], 'support-topic');

    $reply = $chat->respond($question, null, $reply['context_token'], 'support-topic');

    expect($reply['message'])->not->toContain('Which product section');
    expect(array_column($reply['presentation']['actions'], 'kind'))->toBe($actions);
    Http::assertNothingSent();
})->with([
    ['Where is my order?', ['login']],
    ['What payment methods do you accept?', []],
    ['Tell me a joke', ['catalog']],
]);

test('a priced new product family does not refine an old section', function () {
    compoundCatalogFixture();
    $monitor = Product::factory()->available()->for(Category::factory()->state(['name' => 'Monitor']))->create(['name' => 'Atlas Monitor']);
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('RAM and motherboard', null, null, 'new-family');

    $reply = $chat->respond('price of monitor', null, $reply['context_token'], 'new-family');

    expect($reply['message'])->toContain($monitor->name)->not->toContain('Which product section');
    Http::assertNothingSent();
});

test('independent keyword and brand searches end old compound prompts', function (string $question, string $category, string $name, string $brand) {
    compoundCatalogFixture();
    $product = Product::factory()->available()->for(Category::factory()->state(['name' => $category]))
        ->create(['name' => $name, 'brand' => $brand]);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('RAM and motherboard', null, null, 'new-keyword');
    $pending = $chat->respond('under PHP 2000', null, $first['context_token'], 'new-keyword');
    expect($pending['message'])->toContain('Which product section');

    $reply = $chat->respond($question, null, $pending['context_token'], 'new-keyword');

    expect(array_column($reply['presentation']['products'], 'id'))->toBe([$product->id]);
    expect($reply['presentation']['choices'])->toBe([]);
    expect(app(ChatbotConversationToken::class)->decode($reply['context_token'], 'new-keyword:guest'))
        ->not->toHaveKeys(['multipart_sections', 'pending_section', 'pending_compound']);
    Http::assertNothingSent();
})->with([
    'bare brand' => ['brother?', 'Printer', 'BROTHER INK BTD100BK', 'Brother'],
    'keyword outside the saved families' => ['pad', 'Cooling Components', 'Laptop Cooler Pad Mikuso NCP-078', 'Mikuso'],
    'Hiligaynon availability' => ['may ara kamo blower?', 'Cleaning & Maintenance Supplies', 'Electric Blower Upspirit', 'Upspirit'],
    'Cebuano availability' => ['naa moy charger?', 'Power Accessories', 'Charger for Laptop Acer', 'Acer'],
    'Tagalog availability' => ['meron kayo coin?', 'Vending & Coin-Op Machine Parts', 'COINSLOT ALLAN 1239', 'Allan'],
]);

test('a subtype from an active compound search selects only its section', function () {
    $storage = Category::factory()->create(['name' => 'Storage']);
    $ssd = Product::factory()->available()->for($storage)->create(['name' => 'Atlas SSD 512GB']);
    $hdd = Product::factory()->available()->for($storage)->create(['name' => 'Atlas HDD 1TB']);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('SSD and HDD', null, null, 'storage-sections');

    $reply = $chat->respond('HDD price', null, $first['context_token'], 'storage-sections');

    expect($reply['message'])->toContain($hdd->name)->not->toContain($ssd->name, 'Which product section');
});

test('compound requests distinguish a mouse from a mouse pad', function () {
    $peripherals = Category::factory()->create(['name' => 'Peripherals']);
    $mouse = Product::factory()->available()->for($peripherals)->create(['name' => 'Atlas Gaming Mouse']);
    $pad = Product::factory()->available()->for($peripherals)->create(['name' => 'Atlas Mouse-Pad']);

    $reply = app(ChatbotConversation::class)->respond('mouse and mouse pad', null, null, 'mouse-types');

    expect(array_column($reply['presentation']['sections'], 'heading'))->toBe(['Mouse', 'Mouse pads']);
    expect(array_column($reply['presentation']['sections'][0]['products'], 'id'))->toBe([$mouse->id]);
    expect(array_column($reply['presentation']['sections'][1]['products'], 'id'))->toBe([$pad->id]);
});

test('pad coin and blower stay independent over consecutive turns after a compound search', function () {
    Product::factory()->available()->for(Category::factory()->state(['name' => 'Laptops & Desktops']))->create(['name' => 'Atlas Laptop']);
    Product::factory()->available()->for(Category::factory()->state(['name' => 'RAM']))->create(['name' => 'Atlas Laptop RAM']);
    $chat = app(ChatbotConversation::class);
    $reply = $chat->respond('laptop and RAM', null, null, 'keyword-sequence');
    expect($reply['presentation']['sections'])->toHaveCount(2);

    foreach ([
        ['pad', 'Cooling Components', 'Laptop Cooler Pad Mikuso NCP-078'],
        ['coin', 'Vending & Coin-Op Machine Parts', 'COINSLOT ALLAN 1239'],
        ['may ara kamo blower?', 'Cleaning & Maintenance Supplies', 'Electric Blower Upspirit'],
    ] as [$question, $category, $name]) {
        $product = Product::factory()->available()->for(Category::factory()->state(['name' => $category]))->create(['name' => $name]);
        $reply = $chat->respond($question, null, $reply['context_token'], 'keyword-sequence');

        expect(array_column($reply['presentation']['products'], 'id'))->toBe([$product->id]);
        expect($reply['presentation']['choices'])->toBe([]);
    }
});
