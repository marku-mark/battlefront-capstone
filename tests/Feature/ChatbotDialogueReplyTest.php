<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotGreetingAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Enums\ChatbotQueryCategory;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Services\Chatbot\ChatbotPresentation;
use GuzzleHttp\Exception\ConnectTimeoutException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\AiException;
use Laravel\Ai\Exceptions\RateLimitedException;
use Laravel\Ai\Prompts\AgentPrompt;

test('both chatbot endpoints show reviewed greeting wording in the selected language', function (
    string $language, string $message, string $opening, string $invitation, string $type, ?string $period,
) {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.greeting_ai' => true,
        'ai_integration.offline' => false, 'ai_integration.gemini.max_calls' => 3, 'battlefront.timezone' => 'Asia/Manila']);
    $this->travelTo('2026-12-10 04:00:00 UTC');
    Http::preventStrayRequests();
    $context = ['language' => $language, 'type' => $type, 'period' => $period, 'first_turn' => true];
    ChatbotGreetingAgent::fake(function (string $prompt) use ($context, $invitation): array {
        expect(json_decode($prompt, true))->toBe($context);

        return ['invitation' => $invitation];
    })->preventStrayPrompts();
    ChatbotValidationAgent::fake(function (string $prompt) use ($context, $invitation): array {
        expect(json_decode($prompt, true))->toBe([...$context, 'invitation' => $invitation]);

        return ['verdict' => 'approve', 'reason' => 'none'];
    })->preventStrayPrompts();

    foreach (['/chatbot' => '', '/api/v1/chatbot' => 'data.'] as $endpoint => $key) {
        $this->postJson($endpoint, ['message' => $message])->assertOk()
            ->assertJsonPath($key.'language', $language)
            ->assertJsonPath($key.'source', 'gemini')
            ->assertJsonPath($key.'message', $opening.' '.$invitation)
            ->assertJsonPath($key.'presentation.intro', $opening.' '.$invitation)
            ->assertJsonPath($key.'presentation.actions.0.kind', 'catalog')
            ->assertJsonPath($key.'presentation.actions.1.kind', 'builder')
            ->assertJsonPath($key.'presentation.actions.2.kind', 'branches');
    }

    ChatbotGreetingAgent::assertPromptedTimes(2);
    ChatbotValidationAgent::assertPromptedTimes(2);
    ChatbotGreetingAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->timeout === 2);
    ChatbotValidationAgent::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->timeout === 2);
})->with([
    ['en', 'How are you?', "I'm here and ready to help.", 'What can I help you with?', 'check_in', null],
    ['tl', 'Kumusta po!', 'Magandang hapon po!', 'Ano po ang maitutulong ko sa inyo?', 'general', 'afternoon'],
    ['ceb', 'Maayong buntag!', 'Maayong buntag!', 'Unsay akong ikatabang nimo?', 'time_of_day', 'morning'],
    ['hil', 'Hello, reply in Hiligaynon.', 'Maayong hapon!', 'Ano ang mabulig ko sa imo?', 'general', 'afternoon'],
]);

test('a greeting uses the localized fallback when reviewed wording is unavailable', function (
    string $condition, int $draftCalls, int $reviewCalls,
) {
    config([
        'ai_integration.enabled' => $condition !== 'master flag off',
        'ai_integration.model_led' => $condition !== 'model-led flag off',
        'ai_integration.greeting_ai' => $condition !== 'greeting flag off',
        'ai_integration.offline' => $condition === 'offline',
        'ai_integration.gemini.max_calls' => $condition === 'budget too small' ? 1 : 3,
        'ai_integration.gemini.enforce_project_limits' => $condition === 'project quota exhausted',
        'ai_integration.gemini.requests_per_minute' => 1,
    ]);
    Http::preventStrayRequests();
    ChatbotGreetingAgent::fake(fn (): array => match ($condition) {
        'timeout' => throw new ConnectTimeoutException('Connection timed out', new Request('POST', 'https://example.test')),
        'provider rate limit' => throw RateLimitedException::forProvider('gemini'),
        'malformed draft' => ['invitation' => 'Visit https://example.com?'],
        default => ['invitation' => 'What would you like help with?'],
    })->preventStrayPrompts();
    ChatbotValidationAgent::fake([match ($condition) {
        'malformed review' => ['verdict' => 'approve'],
        default => ['verdict' => 'reject', 'reason' => 'wrong_language'],
    }])->preventStrayPrompts();

    $this->postJson('/api/v1/chatbot', ['message' => 'Good morning!'])->assertOk()
        ->assertJsonPath('data.source', 'fallback')
        ->assertJsonPath('data.message', 'Good morning! How can I help you with Battlefront today?')
        ->assertJsonPath('data.presentation.intro', 'Good morning! How can I help you with Battlefront today?');

    ChatbotGreetingAgent::assertPromptedTimes($draftCalls);
    ChatbotValidationAgent::assertPromptedTimes($reviewCalls);
})->with([
    ['master flag off', 0, 0],
    ['model-led flag off', 0, 0],
    ['greeting flag off', 0, 0],
    ['offline', 0, 0],
    ['budget too small', 0, 0],
    ['project quota exhausted', 0, 0],
    ['timeout', 1, 0],
    ['provider rate limit', 1, 0],
    ['malformed draft', 1, 0],
    ['malformed review', 1, 1],
    ['rejected review', 1, 1],
]);

test('general greetings follow Battlefront local time on web and mobile', function (string $language, string $message, array $openings) {
    config(['battlefront.timezone' => 'Asia/Manila', 'ai_integration.enabled' => true]);
    Http::preventStrayRequests();

    foreach ($openings as $instant => $opening) {
        $this->travelTo($instant.' UTC');

        $web = $this->postJson('/chatbot', ['message' => $message])->assertOk()->assertJsonPath('language', $language);
        $mobile = $this->postJson('/api/v1/chatbot', ['message' => $message])->assertOk()->assertJsonPath('data.language', $language);

        expect($web->json('message'))->toStartWith($opening)->toBe($mobile->json('data.message'));
    }

    Http::assertNothingSent();
})->with([
    'English' => ['en', 'Hey there!', ['2026-12-10 01:00:00' => 'Good morning!', '2026-12-10 04:00:00' => 'Good afternoon!', '2026-12-10 10:00:00' => 'Good evening!']],
    'Tagalog' => ['tl', 'Kumusta po!', ['2026-12-10 01:00:00' => 'Magandang umaga po!', '2026-12-10 04:00:00' => 'Magandang hapon po!', '2026-12-10 10:00:00' => 'Magandang gabi po!']],
    'Cebuano' => ['ceb', 'Hello! Reply in Cebuano.', ['2026-12-10 01:00:00' => 'Maayong buntag!', '2026-12-10 04:00:00' => 'Maayong hapon!', '2026-12-10 10:00:00' => 'Maayong gabii!']],
    'Hiligaynon' => ['hil', 'Hello! Reply in Hiligaynon.', ['2026-12-10 01:00:00' => 'Maayong aga!', '2026-12-10 04:00:00' => 'Maayong hapon!', '2026-12-10 10:00:00' => 'Maayong gab-i!']],
]);

test('a distinct greeting picks its language and keeps the time of day the customer used', function (string $message, string $language, string $opening) {
    $this->travelTo('2026-12-10 10:00:00 UTC');

    $response = $this->postJson('/api/v1/chatbot', ['message' => $message])
        ->assertOk()
        ->assertJsonPath('data.language', $language);

    expect($response->json('data.message'))->toStartWith($opening);
})->with([
    ['Good morning!', 'en', 'Good morning!'],
    ['Magandang umaga po!', 'tl', 'Magandang umaga po!'],
    ['Maayong   buntag!', 'ceb', 'Maayong buntag!'],
    ['Maayong aga!', 'hil', 'Maayong aga!'],
]);

test('repeated greetings vary in the same conversation and a new chat starts fresh', function (string $language, string $firstMessage, string $opening, bool $mobile) {
    config(['battlefront.timezone' => 'Asia/Manila', 'ai_integration.enabled' => false]);
    $this->travelTo('2026-12-10 04:00:00 UTC');
    if (! $mobile) {
        $this->withSession([]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }
    $endpoint = $mobile ? '/api/v1/chatbot' : '/chatbot';
    $key = $mobile ? 'data.' : '';
    $token = null;
    $replies = [];
    foreach ([$firstMessage, 'hey', 'hi', 'hi', 'hi'] as $message) {
        $reply = $this->postJson($endpoint, ['message' => $message, 'context_token' => $token])->assertOk()
            ->assertJsonPath($key.'language', $language);
        $token = $reply->json($key.'context_token');
        $replies[] = $reply->json($key.'message');
        $this->travel(61)->seconds();
    }

    expect($replies[0])->toStartWith($opening);
    expect(array_unique(array_slice($replies, 0, 4)))->toHaveCount(4);
    expect($replies[4])->toBe($replies[1]);
    $this->postJson($endpoint, ['message' => $firstMessage])->assertOk()
        ->assertJsonPath($key.'message', $replies[0]);
})->with([
    'English' => ['en', 'hey bro', 'Good afternoon!', false],
    'Tagalog' => ['tl', 'Kumusta po!', 'Magandang hapon po!', true],
    'Cebuano' => ['ceb', 'Hello! Reply in Cebuano.', 'Maayong hapon!', true],
    'Hiligaynon' => ['hil', 'Hello! Reply in Hiligaynon.', 'Maayong hapon!', false],
]);

test('a standalone check-in gets a conversational reply', function () {
    $reply = $this->postJson('/chatbot', ['message' => 'How are you doing?'])->assertOk();

    expect($reply->json('message'))->toStartWith("I'm here and ready to help.");
});

test('greetings respect the current conversation language and explicit changes', function () {
    $this->travelTo('2026-12-10 04:00:00 UTC');

    $first = $this->postJson('/api/v1/chatbot', ['message' => 'Maayong buntag!'])
        ->assertOk()
        ->assertJsonPath('data.language', 'ceb');
    $shared = $this->postJson('/api/v1/chatbot', ['message' => 'Maayong hapon!', 'context_token' => $first->json('data.context_token')])
        ->assertOk()
        ->assertJsonPath('data.language', 'ceb');
    $preferred = $this->postJson('/api/v1/chatbot', ['message' => 'Hello! Reply in Hiligaynon.', 'context_token' => $shared->json('data.context_token')])
        ->assertOk()
        ->assertJsonPath('data.language', 'hil');
    $greeting = $this->postJson('/api/v1/chatbot', ['message' => 'Maayong gabii!', 'context_token' => $preferred->json('data.context_token')])
        ->assertOk()
        ->assertJsonPath('data.language', 'hil');

    expect($greeting->json('data.message'))->toStartWith('Maayong gab-i!');
});

test('the first greeting offers localized destinations while an ongoing greeting stays focused', function () {
    $first = $this->postJson('/api/v1/chatbot', ['message' => 'Maayong aga!'])->assertOk();
    $first->assertJsonPath('data.presentation.actions', [
        ['kind' => 'catalog', 'label' => 'Tan-awa ang mga produkto'],
        ['kind' => 'builder', 'label' => 'Abrihi ang PC Builder'],
        ['kind' => 'branches', 'label' => 'Tan-awa ang mga branch'],
    ]);

    foreach (['Hello!', 'Salamat gid!'] as $message) {
        $this->postJson('/api/v1/chatbot', ['message' => $message, 'context_token' => $first->json('data.context_token')])
            ->assertOk()
            ->assertJsonPath('data.presentation.actions', []);
    }
});

test('capability questions get a local overview and the same shortcuts on web and mobile', function (string $message, string $language, string $opening, string $builderLabel) {
    config(['ai_integration.enabled' => true]);
    Http::preventStrayRequests();

    $web = $this->postJson('/chatbot', ['message' => $message])->assertOk()
        ->assertJsonPath('language', $language)
        ->assertJsonPath('source', 'fallback')
        ->assertJsonPath('presentation.actions.1.label', $builderLabel);
    $mobile = $this->postJson('/api/v1/chatbot', ['message' => $message])->assertOk()
        ->assertJsonPath('data.language', $language)
        ->assertJsonPath('data.message', $web->json('message'))
        ->assertJsonPath('data.presentation.actions', $web->json('presentation.actions'));

    expect($mobile->json('data.presentation.intro'))->toStartWith($opening);
    expect(array_column($mobile->json('data.presentation.actions'), 'kind'))->toBe(['catalog', 'builder', 'branches']);
    Http::assertNothingSent();
})->with([
    'English' => ['Hi, what can you do?', 'en', 'I can help you find products', 'Open PC Builder'],
    'Tagalog' => ['Ano ang puwede kong itanong?', 'tl', 'Makakatulong ako sa paghahanap ng produkto', 'Buksan ang PC Builder'],
    'Cebuano' => ['Unsa ang pwede nako ipangutana?', 'ceb', 'Makatabang ko sa pagpangita og produkto', 'Ablihi ang PC Builder'],
    'Hiligaynon' => ['Ano ang pwede ko ipamangkot?', 'hil', 'Makabulig ako sa pagpangita sang produkto', 'Abrihi ang PC Builder'],
]);

test('a private order question with a greeting still uses the order support flow', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.greeting_ai' => true]);
    Http::preventStrayRequests();
    ChatbotGreetingAgent::fake()->preventStrayPrompts();

    $response = $this->postJson('/api/v1/chatbot', ['message' => 'Hi, can you help me check my order?'])
        ->assertOk()
        ->assertJsonPath('data.retain_in_browser', false);

    expect(array_column($response->json('data.presentation.actions'), 'kind'))->not->toContain('catalog', 'builder', 'branches');
    ChatbotGreetingAgent::assertNeverPrompted();
});

test('a standalone greeting inside a private order conversation stays local', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.greeting_ai' => true]);
    Http::preventStrayRequests();
    ChatbotGreetingAgent::fake()->preventStrayPrompts();
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create();
    $this->withToken($customer->createToken('Phone')->plainTextToken);

    $status = $this->postJson('/api/v1/chatbot', ['message' => 'Status of '.$order->reference])
        ->assertOk()->assertJsonPath('data.retain_in_browser', false);
    $greeting = $this->postJson('/api/v1/chatbot', ['message' => 'Hello!', 'context_token' => $status->json('data.context_token')])
        ->assertOk()->assertJsonPath('data.source', 'fallback')->assertJsonPath('data.retain_in_browser', false);
    expect($greeting->json('data.presentation.actions'))->toBe([]);
    ChatbotGreetingAgent::assertNeverPrompted();
});

test('web and mobile replies use the same finalized presentation text', function (string $question) {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    Product::factory()->available()->for(Category::factory()->create(['name' => 'Monitor']))
        ->create(['name' => 'Atlas Monitor', 'price' => 2200, 'discount_price' => null]);
    Branch::factory()->create(['city' => 'Sagay']);

    $web = $this->postJson('/chatbot', ['message' => $question])->assertOk();
    $mobile = $this->postJson('/api/v1/chatbot', ['message' => $question])->assertOk();
    $message = $web->json('message');

    expect($message)->not->toBeEmpty()
        ->toBe($mobile->json('data.message'));
    expect($message)->toContain($web->json('presentation.intro'));
})->with([
    'greeting' => 'Hello!',
    'unfamiliar topic' => 'Can a cloud Moonberry forecast the weather?',
    'unsupported' => 'Tell me a joke.',
    'clarification' => 'Can you find me a laptop?',
    'no match' => 'Show monitors under PHP 1000.',
    'product result' => 'Show me monitors.',
    'branch' => 'Where is the Sagay branch?',
    'payment guidance' => 'What payment methods do you accept?',
    'private support' => 'Where is my order?',
    'comparison' => 'Compare Atlas Monitor and Beacon Monitor.',
]);

test('shopping replies narrow a search across a greeting budget use and correction', function (bool $mobile) {
    config(['ai_integration.enabled' => false, 'ai_integration.full_catalog_pipeline' => false, 'scout.driver' => 'null']);
    $category = Category::factory()->create(['name' => 'Laptops & Desktops']);
    $models = [
        'LAPTOP CHUWI Hi10 X2 (2IN1 TABLET LAPTOP)', 'LAPTOP ASUS VIVOBOOK 1404V',
        'LAPTOP HP 255R G10', 'Brandnew LAPTOP HP 15-FD0079WM (N200 / 4GB / 128GB',
        'LAPTOP THUNDEROBOT 911MT I5-12450H', 'LAPTOP ACER ASPIRE GO 15 AG15-21PT-R5GQ',
    ];
    $items = collect($models)->map(fn (string $name, int $index): Product => Product::factory()->for($category)->available()->create([
        'name' => $name, 'price' => 10000 + $index * 10000, 'discount_price' => null,
    ]));
    $endpoint = $mobile ? '/api/v1/chatbot' : '/chatbot';
    if (! $mobile) {
        $this->withSession([]);
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
    }
    $key = $mobile ? 'data.' : '';
    $send = fn (string $question, ?string $context = null) => $this->postJson($endpoint, [
        'message' => $question, 'context_token' => $context,
    ])->assertOk();
    $first = $send('hey brother, can you find me a laptop?')
        ->assertJsonPath($key.'presentation.intro', 'Sure, I can help you find a laptop. What’s your budget, and what will you mainly use it for?')
        ->assertJsonCount(0, $key.'presentation.products');
    foreach ($models as $name) {
        expect($first->json($key.'message'))->not->toContain($name);
    }
    $thanks = $send('Thank you!', $first->json($key.'context_token'))
        ->assertJsonPath($key.'message', "You're welcome.");
    $this->travel(61)->seconds();
    $greeting = $send('Hey again', $thanks->json($key.'context_token'));
    $budget = $send('30k', $greeting->json($key.'context_token'))
        ->assertJsonPath($key.'presentation.intro', 'What will you mainly use it for?')
        ->assertJsonCount(0, $key.'presentation.products');
    $use = $send('for school', $budget->json($key.'context_token'))
        ->assertJsonCount(3, $key.'presentation.products');
    expect($use->json($key.'presentation.intro'))->toContain('intended use')->not->toContain('?');
    $correction = $send('Actually, under PHP 20,000', $use->json($key.'context_token'))
        ->assertJsonCount(1, $key.'presentation.products')
        ->assertJsonPath($key.'presentation.products.0.id', $items[0]->id);
    expect($correction->json($key.'message'))->not->toContain('What’s your budget', 'What will you mainly use it for');
})->with([false, true]);

test('a reviewed catalog list adds no card facts to the opening and preserves meaningful advice', function () {
    $products = [
        ['id' => 1, 'name' => 'LAPTOP X1.2 (16GB, DDR4)', 'price' => '15000.00'],
        ['id' => 2, 'name' => 'LAPTOP Y2 (N200 / 4GB / 128GB', 'price' => '12000.00'],
    ];
    $formatter = app(ChatbotPresentation::class);
    $result = $formatter->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini',
        'message' => 'We have two laptops available at Sagay. We carry LAPTOP X1.2 (16GB, DDR4), and LAPTOP Y2 (N200 / 4GB / 128GB. Check whether the keyboard layout suits you.',
    ], ['products' => $products], 'find me a laptop', null, 'en');
    $result = $formatter->finalize($result, 'en');

    expect($result['intro'])->toContain('Check whether the keyboard layout suits you.')->not->toContain('We carry', 'LAPTOP X1.2');
});

test('multilingual stock lists appear only on the cards and keep adjacent advice', function (string $language, string $opening, string $listing, string $advice) {
    $products = [
        ['id' => 1, 'name' => 'ACER MONITOR 22INCH'],
        ['id' => 2, 'name' => 'MONITOR DELL 24\\ SE2425HM"'],
    ];
    $formatter = app(ChatbotPresentation::class);
    $presentation = $formatter->build([
        'category' => ChatbotQueryCategory::Product, 'source' => 'gemini',
        'message' => "{$opening}: {$listing}. {$advice}\n\nProduct name: MONITOR DELL 24 SE2425HM\nPrice: PHP 6,200.00\nLink: View Product",
    ], ['products' => $products, 'search_query' => 'monitor'], 'Show monitors', null, $language);
    $presentation = $formatter->finalize($presentation, $language);

    expect($presentation['intro'])->toBe("{$opening}. {$advice}");
    expect(array_column($presentation['products'], 'name'))->toBe(array_column($products, 'name'));
    expect(collect($presentation['actions'])->firstWhere('kind', 'catalog')['query'])->toBe('monitor');
})->with([
    ['ceb', 'Ania ang mga available na monitor sa Sagay', 'ang ACER MONITOR 22INCH nga low stock naay 1 ka buok, ug ang MONITOR DELL 24 SE2425HM nga low stock naay 1 ka buok', 'Susiha ang port sa imong computer.'],
    ['hil', 'Ari ang mga monitor sa Sagay', 'ang ACER MONITOR 22INCH may ara 2 ka bilog, kag ang MONITOR DELL 24 SE2425HM may ara 1 ka bilog', 'Usisaa ang port sang imo computer.'],
    ['tl', 'Narito ang mga monitor sa Sagay', 'ang ACER MONITOR 22INCH ay may 2 pirasong stock, at ang MONITOR DELL 24 SE2425HM ay may 1 pirasong stock', 'Tingnan ang port ng computer mo.'],
    ['en', 'Here are the monitors at Sagay', 'the ACER MONITOR 22INCH has 2 in stock and the MONITOR DELL 24 SE2425HM has only 1 left in stock', 'Check your computer’s video port.'],
]);

test('a novel catalog question can receive fresh reviewed wording or a factual fallback', function (string $verdict) {
    config(['ai_integration.enabled' => true, 'ai_integration.full_catalog_pipeline' => false,
        'ai_integration.model_led' => false, 'ai_integration.gemini.max_calls' => 2,
        'ai_integration.gemini.tokens_per_minute' => 20000, 'scout.driver' => 'null']);
    $category = Category::factory()->create(['name' => 'Storage']);
    $first = Product::factory()->for($category)->available()->create(['name' => 'Atlas SSD', 'price' => 2000, 'discount_price' => null]);
    $second = Product::factory()->for($category)->available()->create(['name' => 'Orion SSD', 'price' => 3000, 'discount_price' => null]);
    $answer = 'Atlas SSD leaves more room in your budget for a separate backup drive.';
    ChatbotEvidenceAgent::fake([['evidence_ids' => ['product:'.$first->id, 'product:'.$second->id], 'answer' => $answer]])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => $verdict]])->preventStrayPrompts();

    $reply = $this->postJson('/chatbot', ['message' => 'Compare Atlas SSD versus Orion SSD prices. I also need to set aside money for a backup drive.'])->assertOk();
    ChatbotEvidenceAgent::assertPromptedTimes(1);
    ChatbotValidationAgent::assertPromptedTimes(1);
    if ($verdict === 'approve') {
        expect($reply->json('presentation.intro'))->toContain($answer);
        $reply->assertJsonPath('source', 'gemini');
    } else {
        expect($reply->json('message'))->not->toContain($answer);
        $reply->assertJsonPath('source', 'fallback');
    }
})->with(['approve', 'reject']);

test('shopping follow-ups use the selected language and narrow a non-laptop category', function (string $language, string $question, string $opening) {
    config(['ai_integration.enabled' => false, 'ai_integration.localization_enabled' => true, 'scout.driver' => 'null']);
    Product::factory()->for(Category::factory()->create(['name' => 'Networking']))->available()->create([
        'name' => 'Atlas Wi-Fi Router', 'price' => 1200, 'discount_price' => null,
    ]);

    $reply = $this->postJson('/api/v1/chatbot', ['message' => $question])->assertOk()
        ->assertJsonPath('data.language', $language)
        ->assertJsonCount(0, 'data.presentation.products');
    expect($reply->json('data.message'))->toContain($opening);
})->with([
    'Tagalog' => ['tl', 'Naghahanap ako ng router. Reply in Tagalog.', 'Saan ninyo ito pangunahing gagamitin?'],
    'Cebuano' => ['ceb', 'Nangita ko og router. Reply in Cebuano.', 'Unsa nimo kini kasagarang gamiton?'],
    'Hiligaynon' => ['hil', 'Nagapangita ako sang router. Reply in Hiligaynon.', 'Sa diin mo ini masami gamiton?'],
]);

test('an empty search offers a verified next move and a new topic clears the shopping context', function () {
    config(['ai_integration.enabled' => false, 'scout.driver' => 'null']);
    Product::factory()->for(Category::factory()->create(['name' => 'RAM']))->available()->create([
        'name' => 'Atlas DDR4 RAM', 'price' => 1200, 'discount_price' => null,
    ]);
    $send = fn (string $question, ?string $token = null) => $this->postJson('/api/v1/chatbot', [
        'message' => $question, 'context_token' => $token,
    ])->assertOk();
    $first = $send('Show me RAM under PHP 500');
    expect($first->json('data.message'))->toContain('Try “any price”')->not->toContain('Atlas DDR4 RAM');
    $relaxed = $send('any price', $first->json('data.context_token'))
        ->assertJsonPath('data.presentation.products.0.name', 'Atlas DDR4 RAM');
    $support = $send('What payment methods do you accept?', $relaxed->json('data.context_token'));
    expect($support->json('data.message'))->not->toContain('Atlas DDR4 RAM');
    $withoutShoppingContext = $send('30k', $support->json('data.context_token'));
    expect($withoutShoppingContext->json('data.presentation.products'))->toBeEmpty();
});

test('an understanding failure still starts a live catalog search and accepts a budget answer', function () {
    config(['ai_integration.enabled' => true, 'ai_integration.model_led' => true, 'ai_integration.full_catalog_pipeline' => false,
        'ai_integration.greeting_ai' => true, 'ai_integration.offline' => false,
        'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    Product::factory()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))->available()->create([
        'name' => 'LAPTOP Atlas Study', 'price' => 18000, 'discount_price' => null,
    ]);
    ChatbotUnderstandingAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();
    ChatbotGreetingAgent::fake([['invitation' => 'What would you like help with?']])->preventStrayPrompts();
    ChatbotValidationAgent::fake([['verdict' => 'approve', 'reason' => 'none']])->preventStrayPrompts();

    $reply = $this->postJson('/api/v1/chatbot', ['message' => 'Hi, can you help me find a laptop?'])->assertOk()
        ->assertJsonPath('data.source', 'fallback')
        ->assertJsonCount(0, 'data.presentation.products');
    expect($reply->json('data.message'))->toContain('What’s your budget');
    ChatbotGreetingAgent::assertNeverPrompted();
    $greeting = $this->postJson('/api/v1/chatbot', ['message' => 'Hey again', 'context_token' => $reply->json('data.context_token')])->assertOk()
        ->assertJsonPath('data.source', 'gemini')
        ->assertJsonPath('data.presentation.actions', []);
    $this->postJson('/api/v1/chatbot', ['message' => '20k', 'context_token' => $greeting->json('data.context_token')])->assertOk()
        ->assertJsonPath('data.presentation.intro', 'What will you mainly use it for?')
        ->assertJsonCount(0, 'data.presentation.products');
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
    ChatbotGreetingAgent::assertPromptedTimes(1);
});
