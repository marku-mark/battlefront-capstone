<?php

use App\Actions\Chatbot\RenderChatbotFallback;
use App\Ai\Agents\ChatbotResponseAgent;
use App\Enums\ChatbotCategory;
use App\Enums\ChatbotQueryCategory;
use App\Models\Branch;
use App\Models\ChatbotKnowledge;
use App\Models\Inventory;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Chatbot\ChatbotConversation;
use GuzzleHttp\Exception\NetworkTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;

test('provider outage returns only the requested confirmed branch information', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException('private error'))->preventStrayPrompts();
    Branch::factory()->create([
        'city' => 'Sagay City',
        'contact_number' => '0938 647 6046',
        'email' => 'battlefrontcomputertrading@gmail.com',
        'address' => 'Unrequested address',
    ]);

    $this->postJson(route('chatbot.store'), ['message' => 'How can I contact the Sagay store?'])
        ->assertOk()->assertJsonPath('source', 'fallback')
        ->assertJsonPath('message', 'Sagay City: Phone: 0938 647 6046. Email: battlefrontcomputertrading@gmail.com.');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('provider outage preserves unavailable branch fields', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    Branch::factory()->create(['city' => 'Escalante City', 'contact_number' => null]);

    $this->postJson(route('chatbot.store'), ['message' => 'How can I contact the Escalante store?'])
        ->assertJsonPath('message', 'Escalante City: Phone: unavailable. Email: unavailable.');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('provider outage asks for a branch instead of choosing one', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    Branch::factory()->create(['city' => 'Sagay City']);
    Branch::factory()->create(['city' => 'Escalante City']);

    $this->postJson(route('chatbot.store'), ['message' => 'Where is your store?'])
        ->assertJsonPath('source', 'fallback')
        ->assertSee('Sagay City')->assertSee('Escalante City')->assertDontSee('Which branch');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('competing FAQ matches clarify before provider generation', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotKnowledge::factory()->create(['category' => ChatbotCategory::Faq, 'question_pattern' => 'How do I search the catalog?', 'response_template' => 'Pickup answer.', 'priority' => 100]);
    ChatbotKnowledge::factory()->create(['category' => ChatbotCategory::Faq, 'question_pattern' => 'How can I search the catalog?', 'response_template' => 'Delivery answer.', 'priority' => 90]);

    $this->postJson(route('chatbot.store'), ['message' => 'How should I search the catalog?'])
        ->assertJsonPath('message', "Which question do you mean?\n\n- How do I search the catalog?\n- How can I search the catalog?");

    ChatbotResponseAgent::assertNeverPrompted();
});

test('an exact approved FAQ is preferred over broader matches without calling the provider', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotKnowledge::factory()->create(['category' => ChatbotCategory::Faq, 'question_pattern' => 'How do I search for products?', 'response_template' => 'Confirmed search guidance.']);
    ChatbotKnowledge::factory()->create(['category' => ChatbotCategory::Faq, 'question_pattern' => 'How do I search the catalog?', 'response_template' => 'Other guidance.']);

    $this->postJson(route('chatbot.store'), ['message' => 'How do I search for products?'])
        ->assertJsonPath('message', 'Confirmed search guidance.');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('provider outage returns catalog price and preserves demo notice', function (string $name, ?string $notice) {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    Product::factory()->create(['name' => $name, 'price' => 1200, 'discount_price' => 1000]);

    $response = $this->postJson(route('chatbot.store'), ['message' => 'What is the price of Aurelius Mouse?'])
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('presentation.products.0.notice', $notice);
    $message = $response->json('message');
    expect($message)->toContain('Product name: '.$name, 'Price: PHP 1,000.00', 'Availability: Stock is unconfirmed', 'Link: Product page unavailable')
        ->not->toContain('/products/');
    if ($notice !== null) {
        expect(substr_count($message, $notice))->toBe(1);
    }

    ChatbotResponseAgent::assertNeverPrompted();
})->with([
    'real' => ['Aurelius Mouse', null],
    'demo' => ['[DEMO] Aurelius Mouse', 'Demo item only; listed prices are samples and Battlefront stock is unconfirmed.'],
]);

test('provider outage distinguishes unknown stock from zero stock', function (?int $quantity, string $expected) {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    $product = Product::factory()->create(['name' => 'Aurelius Mouse']);
    if ($quantity !== null) {
        Inventory::factory()->for($product)->create(['quantity' => $quantity]);
    }

    $response = $this->postJson(route('chatbot.store'), ['message' => 'Is Aurelius Mouse available?'])
        ->assertJsonPath('source', 'fallback');

    expect($response->json('message'))->toContain($expected);
    ChatbotResponseAgent::assertNeverPrompted();
})->with([
    'unknown' => [null, 'Sagay stock information is unavailable.'],
    'zero' => [0, 'Availability: Out of stock at Sagay — 0 available'],
    'available' => [3, '— 3 available'],
]);

test('provider outage lists matching product prices without forced selection', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    Product::factory()->available()->create(['name' => 'Aurelius Mouse']);
    Product::factory()->available()->create(['name' => 'Aurelius Keyboard']);

    $response = $this->postJson(route('chatbot.store'), ['message' => 'What is the price of Aurelius?']);

    expect($response->json('message'))->toContain('Aurelius Mouse', 'Aurelius Keyboard', 'PHP')->not->toContain('Which product');
    ChatbotResponseAgent::assertNeverPrompted();
});

test('product replies keep details together and separate products with one blank line', function () {
    $products = array_map(fn (string $name, string $price, int $quantity): array => [
        'name' => $name, 'price' => $price, 'discount_price' => null, 'is_demo' => false,
        'inventory' => ['status' => 'in_stock', 'quantity' => $quantity],
    ], ['PRINTER CANON PIXMA E410', 'PRINTER EPSON ECOTANK L121'], ['3900.00', '5495.00'], [1, 17]);

    $message = app(RenderChatbotFallback::class)->execute(
        ChatbotQueryCategory::Product, 'printers', ['products' => $products],
    );

    expect($message)->toBe("PRINTER CANON PIXMA E410.\nListed price: PHP 3,900.00.\nSagay stock: 1 available.\n\nPRINTER EPSON ECOTANK L121.\nListed price: PHP 5,495.00.\nSagay stock: 17 available.");
});

test('owned payment status is returned locally without private order fields', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->paidWithGCash()->create(['recipient_name' => 'Private recipient']);

    $this->actingAs($customer)->postJson(route('chatbot.store'), ['message' => 'What is the payment status of '.$order->reference.'?'])
        ->assertJsonPath('message', $order->reference.": Order status: Pending.\n\nFulfillment: Pickup.\n\nPayment method: GCash. Payment status: Pending.")
        ->assertJsonPath('source', 'fallback');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('provider outage cannot expose another customers order', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    $order = Order::factory()->create();

    $this->actingAs(User::factory()->customer()->create())
        ->postJson(route('chatbot.store'), ['message' => 'What is the status of '.$order->reference.'?'])
        ->assertJsonPath('message', "I couldn't find a matching order in your account.");

    ChatbotResponseAgent::assertNeverPrompted();
});

test('fallback conversation follow ups retrieve current stock and respect deactivation', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    $product = Product::factory()->create(['name' => 'Aurelius Mouse', 'price' => 1000]);
    $inventory = Inventory::factory()->for($product)->create(['quantity' => 3]);
    $chat = app(ChatbotConversation::class);
    $first = $chat->respond('Price of Aurelius Mouse?', null, null, 'session');
    $inventory->update(['quantity' => 0]);

    $second = $chat->respond('Is it available?', null, $first['context_token'], 'session');
    $product->update(['is_active' => false]);
    $third = $chat->respond('Is it available?', null, $second['context_token'], 'session');

    expect($second['message'])->toContain('Currently out of stock at Sagay.');
    expect($third['message'])->toContain("I couldn't find a matching product");
    ChatbotResponseAgent::assertNeverPrompted();
});

test('confirmed timeout still returns configured operating hours', function () {
    Http::preventStrayRequests();
    config(['battlefront.operating_hours' => '8:00 AM–6:00 PM']);
    ChatbotResponseAgent::fake(fn () => throw new NetworkTimeoutException(
        'Private transport error', new Request('POST', 'https://example.test'),
    ))->preventStrayPrompts();
    Branch::factory()->create(['city' => 'Sagay City']);

    $this->postJson(route('chatbot.store'), ['message' => 'What are the Sagay store hours?'])
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('message', 'Sagay City: Operating hours: 8:00 AM–6:00 PM.');

    ChatbotResponseAgent::assertNeverPrompted();
});

test('blank approved knowledge never becomes an empty customer reply after provider failure', function () {
    Http::preventStrayRequests();
    ChatbotResponseAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotKnowledge::factory()->create(['category' => ChatbotCategory::Faq, 'question_pattern' => 'How do I search for products?', 'response_template' => '   ']);

    $this->postJson(route('chatbot.store'), ['message' => 'How do I search for products?'])
        ->assertJsonPath('message', 'Approved information for that question is currently unavailable.');

    ChatbotResponseAgent::assertNeverPrompted();
});
