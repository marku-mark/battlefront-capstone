<?php

use App\Ai\Agents\ChatbotEvidenceAgent;
use App\Ai\Agents\ChatbotUnderstandingAgent;
use App\Ai\Agents\ChatbotValidationAgent;
use App\Enums\ChatbotQueryCategory;
use App\Models\Branch;
use App\Models\Category;
use App\Models\Product;
use App\Services\Chatbot\ChatbotPresentation;
use Laravel\Ai\Exceptions\AiException;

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
    $budget = $send('30k', $thanks->json($key.'context_token'))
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
        'ai_integration.gemini.max_calls' => 3, 'ai_integration.gemini.tokens_per_minute' => 30000, 'scout.driver' => 'null']);
    Product::factory()->for(Category::factory()->create(['name' => 'Laptops & Desktops']))->available()->create([
        'name' => 'LAPTOP Atlas Study', 'price' => 18000, 'discount_price' => null,
    ]);
    ChatbotUnderstandingAgent::fake(fn () => throw new AiException)->preventStrayPrompts();
    ChatbotEvidenceAgent::fake()->preventStrayPrompts();

    $reply = $this->postJson('/api/v1/chatbot', ['message' => 'Can you help me find a laptop?'])->assertOk()
        ->assertJsonPath('data.source', 'fallback')
        ->assertJsonCount(0, 'data.presentation.products');
    expect($reply->json('data.message'))->toContain('What’s your budget');
    $this->postJson('/api/v1/chatbot', ['message' => '20k', 'context_token' => $reply->json('data.context_token')])->assertOk()
        ->assertJsonPath('data.presentation.intro', 'What will you mainly use it for?')
        ->assertJsonCount(0, 'data.presentation.products');
    ChatbotUnderstandingAgent::assertPromptedTimes(1);
    ChatbotEvidenceAgent::assertNeverPrompted();
});
