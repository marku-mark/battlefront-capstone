<?php

use App\Enums\PaymentMethod;
use App\Jobs\ProcessPayMongoWebhook;
use App\Jobs\ReconcilePayMongoOrder;
use App\Models\Order;
use App\Models\PayMongoFlow;
use App\Models\PayMongoWebhookInbox;
use App\Models\User;
use App\Services\CustomerOrderPresenter;
use App\Services\PayMongo\ReconcilePayMongoReturn;
use App\Services\PayMongo\RetryDirectOnlineBanking;
use App\Services\PayMongo\StartDirectQrPh;
use App\Services\PayMongo\StartHostedCheckout;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.paymongo.enabled' => true, 'services.paymongo.mode' => 'test', 'services.paymongo.secret_key' => 'sk_test_fake']);
    $this->customer = User::factory()->customer()->create();
    $this->order = Order::factory()->for($this->customer)->create([
        'payment_method' => PaymentMethod::Online, 'payment_origin' => 'paymongo', 'total_amount' => '100.00',
    ]);
    $this->flow = PayMongoFlow::query()->create([
        'order_id' => $this->order->id, 'active_slot' => 'active', 'mode' => 'test',
        'channel' => 'hosted_checkout', 'status' => 'open', 'amount_minor' => 10000, 'currency' => 'PHP',
        'checkout_session_id' => 'cs_old', 'checkout_url' => 'https://checkout.paymongo.com/cs_old',
        'merchant_cutoff_at' => $this->order->created_at->copy()->addDay(),
    ]);
});

test('retry resumes active sessions and replaces confirmed expired sessions', function (string $status) {
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
            'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => $status,
                'checkout_url' => 'https://checkout.paymongo.com/cs_old', 'payments' => []],
        ]]),
        'https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => [
            'id' => 'cs_new', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_new'],
        ]]),
    ]);
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('payment.checkout_url', 'https://checkout.paymongo.com/'.($status === 'active' ? 'cs_old' : 'cs_new'));
    expect(Order::query()->count())->toBe(1)
        ->and(PayMongoFlow::query()->where('active_slot', 'active')->count())->toBe(1);
    Http::assertSentCount($status === 'active' ? 1 : 2);
    if ($status === 'expired') {
        expect($this->flow->fresh()->active_slot)->toBeNull()
            ->and(PayMongoFlow::query()->latest('id')->first()->merchant_cutoff_at->equalTo($this->flow->merchant_cutoff_at))->toBeTrue();
    }
})->with(['active', 'expired']);

test('uncertain provider state never creates a replacement', function () {
    Http::fake(['*' => Http::response(['data' => ['id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'processing']]])]);
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);
    Http::assertSentCount(1);
    expect(PayMongoFlow::query()->count())->toBe(1);
});

test('hosted checkout uses confirmed payment before looking up its payment intent', function (string $entryPoint) {
    $this->flow->update(['status' => 'reconciliation_required']);
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
            'id' => 'cs_old',
            'attributes' => [
                'livemode' => false, 'status' => 'active', 'payment_intent' => ['id' => 'pi_unavailable'],
                'payments' => [[
                    'id' => 'pay_confirmed',
                    'attributes' => ['status' => 'paid', 'amount' => 10000, 'currency' => 'PHP', 'source' => ['type' => 'card']],
                ]],
            ],
        ]]),
        'https://api.paymongo.com/v1/payment_intents/pi_unavailable' => Http::response([], 503),
    ]);

    if ($entryPoint === 'worker') {
        app()->call([new ReconcilePayMongoOrder($this->flow->id), 'handle']);
    } elseif ($entryPoint === 'mobile') {
        $this->withToken($this->customer->createToken('retry')->plainTextToken)
            ->postJson(route('api.v1.orders.paymongo.retry', $this->order))
            ->assertOk()->assertJsonPath('payment.status', 'payment_verified')
            ->assertJsonMissingPath('payment.redirect_url');
    } elseif ($entryPoint === 'web JSON') {
        $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
            ->assertOk()->assertJsonPath('payment.status', 'payment_verified')
            ->assertJsonMissingPath('payment.checkout_url');
    } else {
        $this->actingAs($this->customer)->post(route('orders.paymongo.retry', $this->order))
            ->assertRedirect(route('orders.show', $this->order))
            ->assertInertiaFlash('toast', ['type' => 'success', 'message' => 'Payment confirmed.']);
    }

    expect($this->order->fresh()->payment_status->value)->toBe('verified');
    expect($this->flow->fresh()->payment_id)->toBe('pay_confirmed');
    $this->assertDatabaseCount('paymongo_flows', 1);
    Http::assertSentCount(1);
})->with(['worker', 'web', 'web JSON', 'mobile']);

test('ambiguous paid evidence keeps hosted checkout in reconciliation', function (string $scenario) {
    $paid = [
        'id' => 'pay_first',
        'attributes' => ['status' => 'paid', 'amount' => 10000, 'currency' => 'PHP'],
    ];
    $payments = $scenario === 'multiple'
        ? [$paid, [...$paid, 'id' => 'pay_second']]
        : [[...$paid, 'attributes' => [...$paid['attributes'], 'amount' => 9000]]];
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => $payments],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertAccepted();

    expect($this->order->fresh()->payment_status->value)->toBe('pending');
    expect($this->flow->fresh()->status)->toBe('reconciliation_required');
    Http::assertSentCount(1);
})->with(['multiple', 'amount mismatch']);

test('ineligible orders cannot retry', function (string $state) {
    $this->order->forceFill(match ($state) {
        'paid' => ['payment_status' => 'verified'],
        'cancelled' => ['status' => 'cancelled'],
        'overdue' => ['created_at' => now()->subDay()],
    })->save();
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);
    Http::assertNothingSent();
})->with(['paid', 'cancelled', 'overdue']);

test('foreign customers cannot retry', function () {
    $this->actingAs(User::factory()->customer()->create())->postJson(route('orders.paymongo.retry', $this->order))->assertNotFound();
    Http::assertNothingSent();
});

test('unrelated requests do not consume the payment retry limit', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active',
            'checkout_url' => 'https://checkout.paymongo.com/cs_old', 'payments' => []],
    ]])]);
    $this->actingAs($this->customer);
    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('wishlist.store'))->assertUnprocessable();
    }

    for ($attempt = 0; $attempt < 10; $attempt++) {
        $this->postJson(route('orders.paymongo.retry', $this->order))->assertOk();
    }

    $this->postJson(route('orders.paymongo.retry', $this->order))
        ->assertTooManyRequests()->assertHeader('Retry-After');
    $this->withToken($this->customer->createToken('retry-limit')->plainTextToken)
        ->postJson(route('api.v1.orders.paymongo.retry', $this->order))
        ->assertTooManyRequests()->assertHeader('Retry-After');
    Http::assertSentCount(10);
});

test('overlapping retries do not call the provider', function () {
    $lock = Cache::lock('paymongo-retry:'.$this->order->id, 120);
    $lock->get();
    try {
        $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

test('provider retrieval failures keep the existing flow', function () {
    Http::fake(['*' => Http::response([], 500)]);
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);
    expect($this->flow->fresh()->active_slot)->toBe('active');
    Http::assertSentCount(1);
});

test('expired sessions with unresolved payment evidence cannot be replaced', function (mixed $payments) {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'expired', 'payments' => $payments],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);

    expect($this->flow->fresh()->active_slot)->toBe('active')
        ->and(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(1);
})->with([
    'pending' => [[['attributes' => ['status' => 'pending']]]],
    'processing' => [[['attributes' => ['status' => 'processing']]]],
    'unknown' => [[['attributes' => ['status' => 'unknown']]]],
    'malformed' => ['invalid'],
]);

test('failed payments reuse a still active checkout session', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active',
            'checkout_url' => 'https://checkout.paymongo.com/cs_old',
            'payments' => [['id' => 'pay_failed', 'attributes' => ['status' => 'failed']]]],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('payment.checkout_url', 'https://checkout.paymongo.com/cs_old');
    Http::assertSentCount(1);
});

test('background reconciliation never generates a replacement session', function () {
    $this->flow->update(['status' => 'reconciliation_required']);
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'expired', 'payments' => []],
    ]])]);

    app()->call([new ReconcilePayMongoOrder($this->flow->id), 'handle']);

    expect($this->flow->fresh()->status)->toBe('closed')
        ->and(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('inactive unresolved history blocks another attempt', function () {
    $this->flow->update(['active_slot' => null, 'status' => 'reconciliation_required']);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);

    Http::assertNothingSent();
    expect(PayMongoFlow::query()->count())->toBe(1);
});

test('definitive setup failure can be retried without deleting history', function () {
    $this->flow->update(['status' => 'failed', 'checkout_session_id' => null, 'checkout_url' => null]);
    $this->flow->operations()->create([
        'operation_id' => (string) Str::uuid(), 'kind' => 'create_checkout_session',
        'idempotency_key' => (string) Str::uuid(), 'request_fingerprint' => str_repeat('a', 64), 'status' => 'failed',
    ]);
    Http::fake(['https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => [
        'id' => 'cs_new', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_new'],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertOk();

    expect($this->flow->fresh()->status)->toBe('closed')
        ->and(PayMongoFlow::query()->count())->toBe(2);
    Http::assertSentCount(1);
});

test('checkout retries send only the saved hosted method and original total', function (string $method) {
    $this->order->update(['hosted_payment_method' => $method]);
    $this->flow->update(['active_slot' => null, 'status' => 'closed']);
    Http::fake(['https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => [
        'id' => 'cs_selected_method', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_selected_method'],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('payment.checkout_url', 'https://checkout.paymongo.com/cs_selected_method');

    Http::assertSent(fn ($request): bool => $request->method() === 'POST'
        && data_get($request->data(), 'data.attributes.payment_method_types') === [$method]
        && data_get($request->data(), 'data.attributes.line_items.0.amount') === 10000);
    Http::assertSentCount(1);
})->with(['card', 'gcash', 'paymaya', 'qrph']);

test('checkout rejections log only safe provider details', function (bool $structured, int $status) {
    Log::spy();
    $this->order->update(['hosted_payment_method' => 'qrph']);
    $this->flow->update(['active_slot' => null, 'status' => 'closed']);
    $body = ['errors' => [
        ['code' => 'parameter_invalid', 'detail' => 'private@example.test', 'source' => ['pointer' => '/data/attributes/line_items/0/amount']],
        ['code' => 'parameter_required', 'source' => ['pointer' => 'attributes.success_url']],
        ['code' => 'sk_test_secret', 'source' => ['pointer' => 'attributes.metadata.private_token']],
    ]];
    Http::fake(['https://api.paymongo.com/v2/checkout_sessions' => Http::response($structured ? $body : '<html>private error</html>', $status)]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertAccepted();

    $flow = PayMongoFlow::query()->latest('id')->firstOrFail();
    $operation = $flow->operations()->firstOrFail();
    expect($flow->status)->toBe($status === 422 ? 'failed' : 'reconciliation_required')
        ->and($operation->status)->toBe($status === 422 ? 'failed' : 'unknown')
        ->and($this->order->fresh()->payment_status->value)->toBe('pending');
    Log::shouldHaveReceived('warning')->once()->with('PayMongo Hosted Checkout creation failed.', [
        'order_reference' => $this->order->reference,
        'operation_id' => $operation->operation_id,
        'mode' => 'test',
        'payment_method' => 'qrph',
        'http_status' => $status,
        'provider_error_codes' => $structured ? ['parameter_invalid', 'parameter_required'] : [],
        'provider_fields' => $structured ? ['data.attributes.line_items.0.amount', 'attributes.success_url'] : [],
    ]);
})->with(['structured rejection' => [true, 422], 'malformed rejection' => [false, 422], 'malformed success' => [false, 200]]);

test('payment confirmed during retrieval prevents replacement', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => function () {
        $this->order->update(['payment_status' => 'verified']);
        $this->flow->update(['status' => 'paid']);

        return Http::response(['data' => [
            'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'expired', 'payments' => []],
        ]]);
    }]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);

    expect($this->flow->fresh()->status)->toBe('paid')
        ->and(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(1);
});

test('hosted recovery lock prevents overlapping provider operations', function () {
    $lock = Cache::lock('paymongo-hosted:'.$this->order->id, 120);
    $lock->get();
    try {
        $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);
        Http::assertNothingSent();
    } finally {
        $lock->release();
    }
});

test('expired session with an ongoing intent cannot be replaced', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'expired', 'payments' => [],
            'payment_intent' => ['attributes' => ['status' => 'processing']]],
    ]])]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);

    expect($this->flow->fresh()->active_slot)->toBe('active');
    Http::assertSentCount(1);
});

test('ambiguous setup errors retain their original operation', function (int $status) {
    $this->flow->update(['active_slot' => null, 'status' => 'closed']);
    Http::fake(['https://api.paymongo.com/v2/checkout_sessions' => Http::response([], $status)]);

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))->assertStatus(202);

    $flow = PayMongoFlow::query()->latest('id')->firstOrFail();
    expect($flow->status)->toBe('reconciliation_required')
        ->and($flow->operations()->firstOrFail()->status)->toBe('unknown');
    Http::assertSentCount(1);
})->with([408, 409, 429]);

test('rate-limited checkout setup waits and recovers with the same idempotency key', function () {
    $this->freezeTime();
    $this->flow->update(['active_slot' => null, 'status' => 'closed']);
    $checkoutUrl = 'https://checkout.paymongo.com/cs_recovered';
    Http::fake(['https://api.paymongo.com/v2/checkout_sessions' => Http::sequence()
        ->push('Too many requests, please try again later.', 429, ['Retry-After' => '120'])
        ->push(['data' => ['id' => 'cs_recovered', 'attributes' => ['checkout_url' => $checkoutUrl]]])]);
    $this->actingAs($this->customer);
    $retry = route('orders.paymongo.retry', $this->order);

    $this->postJson($retry)->assertAccepted();
    $flow = PayMongoFlow::query()->latest('id')->firstOrFail();
    $operation = $flow->operations()->firstOrFail();
    $this->travel(1)->minute();
    $this->postJson($retry)->assertAccepted();
    app()->call([new ReconcilePayMongoOrder($flow->id), 'handle']);
    Http::assertSentCount(1);

    $this->travel(1)->minute();
    $this->postJson($retry)->assertOk()->assertJsonPath('payment.checkout_url', $checkoutUrl);

    expect($flow->fresh()->status)->toBe('open');
    expect($flow->fresh()->recovery_reason)->toBeNull();
    expect($operation->fresh()->status)->toBe('completed');
    expect($flow->operations()->count())->toBe(1);
    expect(Http::recorded()->map(fn (array $exchange) => $exchange[0]->header('Idempotency-Key')[0])->all())
        ->toBe([$operation->idempotency_key, $operation->idempotency_key]);
});

test('confirmed failure shows retry and successful resume switches back to continue', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active',
            'checkout_url' => 'https://checkout.paymongo.com/cs_old',
            'payments' => [['id' => 'pay_failed', 'attributes' => ['status' => 'failed']]]],
    ]])]);
    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    $presenter = app(CustomerOrderPresenter::class);
    $payment = $presenter->detail($this->order->fresh())['payment'];
    expect($payment['action'])->toBe('retry')->and($payment['checkout_url'])->toBeNull()
        ->and($payment['can_retry_hosted'])->toBeTrue();

    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('data.payment.action', 'continue')
        ->assertJsonPath('data.payment.can_retry_hosted', false)
        ->assertJsonPath('payment.checkout_url', 'https://checkout.paymongo.com/cs_old');

    $this->travel(6)->seconds();
    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order->fresh());
    expect($presenter->detail($this->order->fresh())['payment']['action'])->toBe('continue');
    expect(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(3);
});

test('hosted actions are exclusive and eligibility removes stale links', function (string $state, ?string $action) {
    if ($state === 'paid') {
        $this->order->update(['payment_status' => 'verified']);
    } elseif ($state === 'cancelled') {
        $this->order->update(['status' => 'cancelled']);
    } elseif ($state === 'overdue') {
        $this->order->forceFill(['created_at' => now()->subDays(2)])->save();
    } else {
        $this->flow->update(['status' => $state]);
    }
    $payment = app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment'];
    expect($payment['action'])->toBe($action)
        ->and($payment['can_retry_hosted'])->toBe($action === 'retry')
        ->and($payment['checkout_url'])->toBe($action === 'continue' ? 'https://checkout.paymongo.com/cs_old' : null);
    Http::assertNothingSent();
})->with([
    ['open', 'continue'], ['closed', 'retry'], ['reconciliation_required', null],
    ['creating', null], ['failed', null], ['paid', null], ['cancelled', null], ['overdue', null],
]);

test('provider expiry found during refresh enables retry without creating payment', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'expired', 'payments' => []],
    ]])]);
    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    $payment = app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment'];
    expect($payment['action'])->toBe('retry')->and($payment['checkout_url'])->toBeNull();
    Http::assertSentCount(1);
});

test('processing evidence hides both payment actions', function () {
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active',
            'payments' => [['id' => 'pay_processing', 'attributes' => ['status' => 'processing']]]],
    ]])]);
    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    $payment = app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment'];
    expect($payment['action'])->toBeNull()->and($payment['checkout_url'])->toBeNull()
        ->and($payment['can_retry_hosted'])->toBeFalse();
    Http::assertSentCount(1);
});

test('hosted failure webhook requests reconciliation without guessing a retry state', function () {
    Bus::fake([ReconcilePayMongoOrder::class]);
    $this->flow->update(['payment_intent_id' => 'pi_current']);
    $inbox = PayMongoWebhookInbox::query()->create([
        'mode' => 'test', 'event_id' => 'evt_failure', 'event_type' => 'payment.failed',
        'resource_id' => 'pay_failed', 'status' => 'received', 'received_at' => now(),
        'verified_data' => ['attributes' => ['payment_intent_id' => 'pi_current', 'payments' => []]],
    ]);
    app()->call([new ProcessPayMongoWebhook($inbox->id), 'handle']);

    expect($this->flow->fresh()->status)->toBe('reconciliation_required');
    Bus::assertDispatched(ReconcilePayMongoOrder::class,
        fn ($job): bool => $job->flowId === $this->flow->id);
    Http::assertNothingSent();
});

test('order page refresh discovers confirmed failure and exposes only retry', function () {
    config(['inertia.ssr.enabled' => false]);
    Http::fake(['https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
        'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active',
            'checkout_url' => 'https://checkout.paymongo.com/cs_old',
            'payments' => [['id' => 'pay_failed', 'attributes' => ['status' => 'failed']]]],
    ]])]);
    $this->actingAs($this->customer)->get(route('orders.show', $this->order))
        ->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('Orders/Show')->where('order.payment.action', 'retry')
        ->where('order.payment.checkout_url', null)->where('order.payment.can_retry_hosted', true));
    Http::assertSentCount(1);
});

test('verified QR expiry enables retry and resumes the same active session', function (string $format) {
    $this->freezeTime();
    $this->flow->update(['hosted_payment_method' => 'qrph']);
    $this->order->update(['hosted_payment_method' => 'qrph']);
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
            'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => [],
                'checkout_url' => 'https://checkout.paymongo.com/cs_old', 'payment_intent' => ['id' => 'pi_qr']],
        ]]),
        'https://api.paymongo.com/v1/payment_intents/pi_qr' => Http::response(['data' => [
            'id' => 'pi_qr', 'attributes' => ['livemode' => false, 'amount' => 10000, 'currency' => 'PHP',
                'status' => 'awaiting_next_action', 'next_action' => ['code' => ['expires_at' => $format === 'iso'
                    ? now()->subMinute()->toISOString() : now()->subMinute()->timestamp]]],
        ]]),
    ]);

    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    expect(app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment']['action'])->toBe('retry');
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('data.payment.action', 'continue');
    expect(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(4);
})->with(['timestamp', 'iso']);

test('current failed intent overrides stale checkout data and can resume', function (bool $expanded, string $evidence) {
    $intent = ['id' => 'pi_failed', 'attributes' => [
        'livemode' => false, 'amount' => 10000, 'currency' => 'PHP',
        'status' => 'awaiting_payment_method', 'updated_at' => 1234567890,
        'last_payment_error' => $evidence === 'error' ? ['code' => 'payment_failed', 'failed_message' => 'Test payment failed'] : null,
        'payments' => $evidence === 'payment' ? [['id' => 'pay_failed_current', 'attributes' => ['status' => 'failed']]] : [],
    ]];
    $staleIntent = $intent;
    $staleIntent['attributes']['status'] = 'awaiting_next_action';
    $staleIntent['attributes']['last_payment_error'] = null;
    $staleIntent['attributes']['payments'] = [];
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
            'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => [],
                'checkout_url' => 'https://checkout.paymongo.com/cs_old',
                'payment_intent' => $expanded ? $staleIntent : ['id' => 'pi_failed']],
        ]]),
        'https://api.paymongo.com/v1/payment_intents/pi_failed' => Http::response(['data' => $intent]),
    ]);

    app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    $payment = app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment'];
    expect($payment['action'])->toBe('retry')->and($payment['checkout_url'])->toBeNull();
    $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order))
        ->assertOk()->assertJsonPath('data.payment.action', 'continue');
    expect(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount(4);
})->with([[true, 'error'], [false, 'error'], [true, 'payment'], [false, 'payment']]);

test('QR test source failure selects retry while its intent still awaits action', function (string $status, array $overrides = [], bool $returning = false) {
    $this->flow->update(['hosted_payment_method' => 'qrph']);
    $this->order->update(['hosted_payment_method' => 'qrph']);
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::response(['data' => [
            'id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => [],
                'checkout_url' => 'https://checkout.paymongo.com/cs_old', 'payment_intent' => ['id' => 'pi_test']],
        ]]),
        'https://api.paymongo.com/v1/payment_intents/pi_test' => Http::response(['data' => [
            'id' => 'pi_test', 'attributes' => ['livemode' => false, 'amount' => 10000, 'currency' => 'PHP',
                'status' => 'awaiting_next_action', 'last_payment_error' => null, 'payments' => [],
                'next_action' => ['code' => ['id' => 'qr_current', 'expires_at' => now()->addMinutes(20)->toISOString(),
                    'test_url' => 'https://secure-authentication.paymongo.com/?id=src_current&code_id=qr_current']]],
        ]]),
        'https://api.paymongo.com/v1/sources/src_current' => Http::response(['data' => [
            'id' => 'src_current', 'attributes' => array_replace(['status' => $status, 'livemode' => false,
                'type' => 'qrph', 'amount' => 10000, 'currency' => 'PHP'], $overrides),
        ]]),
    ]);

    if ($returning) {
        $this->actingAs($this->customer)
            ->get(route('orders.show', ['order' => $this->order, 'paymongo_return' => 1]))
            ->assertRedirect(route('orders.show', ['order' => $this->order, 'paymongo_returned' => 1]));
    } else {
        app(ReconcilePayMongoReturn::class)->refreshHosted($this->order);
    }
    $payment = app(CustomerOrderPresenter::class)->detail($this->order->fresh())['payment'];
    $uncertain = $overrides !== [] || in_array($status, ['consumed', 'processing'], true);
    $failed = ! $uncertain && in_array($status, ['failed', 'expired', 'cancelled'], true);
    expect($payment['action'])->toBe($uncertain ? null : ($failed ? 'retry' : 'continue'))
        ->and($payment['can_retry_hosted'])->toBe($failed);
    if ($failed) {
        expect($payment['checkout_url'])->toBeNull();
    }
    if ($status === 'expired' && ! $uncertain) {
        expect($payment['notice'])->toContain('Your payment attempt expired.');
        expect($this->flow->fresh()->recovery_outcome)->toBe('expired');
    }
    expect($this->order->fresh()->status->value)->toBe('pending')
        ->and($this->order->fresh()->payment_status->value)->toBe('pending');
    expect(PayMongoFlow::query()->count())->toBe(1);
    Http::assertSentCount($returning ? 4 : 3);
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
})->with([
    ['failed'], ['expired'], ['cancelled'], ['pending'], ['chargeable'], ['consumed'], ['processing'],
    ['failed', ['currency' => 'USD']], ['failed', ['amount' => 9999]], ['failed', ['livemode' => true]],
    ['expired', [], true], ['failed', [], true], ['processing', [], true],
    ['expired', ['amount' => 9999], true],
]);

test('terminal QR test sources require confirmed session closure before a fresh retry', function (string $sourceStatus, string $closure) {
    $this->flow->update(['hosted_payment_method' => 'qrph']);
    $this->order->update(['hosted_payment_method' => 'qrph']);
    $session = ['id' => 'cs_old', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => [],
        'checkout_url' => 'https://checkout.paymongo.com/cs_old', 'payment_intent' => ['id' => 'pi_test']]];
    $intent = ['id' => 'pi_test', 'attributes' => ['livemode' => false, 'amount' => 10000, 'currency' => 'PHP',
        'status' => 'awaiting_next_action', 'payments' => [],
        'next_action' => ['code' => ['id' => 'qr_current',
            'test_url' => 'https://secure-authentication.paymongo.com/?id=src_current&code_id=qr_current']]]];
    $closingIntent = $intent;
    if ($closure === 'processing') {
        $closingIntent['attributes']['status'] = 'processing';
    }
    $closedSession = $session;
    $closedIntent = $intent;
    if ($closure === 'closed') {
        $closedSession['attributes']['status'] = 'expired';
        $closedIntent['attributes']['status'] = 'cancelled';
    }
    Http::fake([
        'https://api.paymongo.com/v1/checkout_sessions/cs_old' => Http::sequence()
            ->push(['data' => $session])->push(['data' => $session])->push(['data' => $closedSession]),
        'https://api.paymongo.com/v1/payment_intents/pi_test' => Http::sequence()
            ->push(['data' => $intent])->push(['data' => $closingIntent])->push(['data' => $closedIntent]),
        'https://api.paymongo.com/v1/sources/src_current' => Http::response(['data' => [
            'id' => 'src_current', 'attributes' => ['status' => $sourceStatus, 'livemode' => false,
                'type' => 'qrph', 'amount' => 10000, 'currency' => 'PHP'],
        ]]),
        'https://api.paymongo.com/v1/checkout_sessions/cs_old/expire' => Http::response([], $closure === 'uncertain' ? 400 : 200),
        'https://api.paymongo.com/v2/checkout_sessions' => Http::response(['data' => [
            'id' => 'cs_new', 'attributes' => ['checkout_url' => 'https://checkout.paymongo.com/cs_new'],
        ]]),
    ]);

    $response = $this->actingAs($this->customer)->postJson(route('orders.paymongo.retry', $this->order));

    if ($closure === 'closed') {
        $response->assertOk()->assertJsonPath('payment.checkout_url', 'https://checkout.paymongo.com/cs_new');
        expect($this->flow->fresh()->status)->toBe('closed')->and($this->flow->fresh()->active_slot)->toBeNull()
            ->and(PayMongoFlow::query()->count())->toBe(2);
        $replacement = PayMongoFlow::query()->where('active_slot', 'active')->sole();
        expect($replacement->hosted_payment_method)->toBe('qrph')
            ->and($replacement->merchant_cutoff_at->equalTo($this->flow->merchant_cutoff_at))->toBeTrue();
        Http::assertSent(fn ($request) => $request->method() === 'POST' && str_ends_with($request->url(), '/cs_old/expire'));
    } else {
        $response->assertStatus(202);
        expect($this->flow->fresh()->active_slot)->toBe('active')->and(PayMongoFlow::query()->count())->toBe(1);
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/v2/checkout_sessions'));
        if ($closure === 'processing') {
            Http::assertNotSent(fn ($request) => $request->method() === 'POST');
        }
    }
    expect($this->order->fresh()->status->value)->toBe('pending')
        ->and($this->order->fresh()->payment_status->value)->toBe('pending');

    if ($closure === 'closed') {
        Http::fake([
            'https://api.paymongo.com/v1/checkout_sessions/cs_new' => Http::response(['data' => [
                'id' => 'cs_new', 'attributes' => ['livemode' => false, 'status' => 'active', 'payments' => [
                    ['id' => 'pay_retry', 'attributes' => ['status' => 'paid', 'amount' => 10000,
                        'net_amount' => 9800, 'currency' => 'PHP', 'source' => ['type' => 'qrph']]],
                ]],
            ]]),
        ]);
        $this->travel(6)->seconds();
        app(ReconcilePayMongoReturn::class)->refreshHosted($this->order->fresh());
        expect($this->order->fresh()->payment_status->value)->toBe('verified')
            ->and($replacement->fresh()->status)->toBe('paid')
            ->and($replacement->fresh()->payment_id)->toBe('pay_retry')
            ->and($this->flow->fresh()->status)->toBe('closed');
    }
})->with([
    ['expired', 'closed'], ['failed', 'closed'], ['cancelled', 'closed'],
    ['expired', 'uncertain'], ['expired', 'processing'],
]);

test('payment retry preserves web and mobile channel contracts', function (bool $mobile, string $channel, bool $ready) {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['payment_method' => 'online', 'payment_origin' => 'paymongo']);
    PayMongoFlow::query()->create([
        'order_id' => $order->id, 'active_slot' => 'active', 'mode' => 'test', 'channel' => $channel,
        'status' => 'open', 'amount_minor' => 10000, 'currency' => 'PHP',
        'merchant_cutoff_at' => now()->addHour(),
        'qr_code_image_url' => $ready ? 'data:image/png;base64,cXI=' : null,
        'qr_expires_at' => $ready ? now()->addMinutes(10) : null,
    ]);
    $url = 'https://payments.example/continue';
    $this->mock(StartHostedCheckout::class)->shouldReceive('execute')->times($channel === 'hosted_checkout' ? 1 : 0)->andReturn($url);
    $this->mock(StartDirectQrPh::class)->shouldReceive('execute')->times($channel === 'direct_qrph' ? 1 : 0);
    $this->mock(RetryDirectOnlineBanking::class)->shouldReceive('execute')->times(in_array($channel, ['hosted_checkout', 'direct_qrph']) ? 0 : 1)->andReturn($url);
    if ($mobile) {
        $this->withToken($customer->createToken('retry')->plainTextToken);
    } else {
        $this->actingAs($customer);
    }

    $response = $this->postJson(route($mobile ? 'api.v1.orders.paymongo.retry' : 'orders.paymongo.retry', $order));

    if ($channel === 'direct_qrph') {
        $response->assertStatus($ready ? 200 : 202)->assertJsonPath('payment.status', $ready ? 'qrph_ready' : 'reconciliation_pending')->assertJsonPath('data.id', $order->id);
    } elseif ($channel === 'hosted_checkout') {
        $response->assertOk()->assertJsonPath('payment.status', 'checkout_ready')->assertJsonPath('payment.'.($mobile ? 'redirect_url' : 'checkout_url'), $url)->assertJsonMissingPath('payment.'.($mobile ? 'checkout_url' : 'redirect_url'));
    } elseif ($mobile) {
        $response->assertExactJson(['payment' => ['redirect_url' => $url]]);
    } else {
        $response->assertRedirect($url);
    }
    expect($order->fresh()->payment_status->value)->toBe('pending');
})->with([false, true])->with([
    'hosted' => ['hosted_checkout', false],
    'QR ready' => ['direct_qrph', true],
    'QR pending' => ['direct_qrph', false],
    'bank' => ['direct_online_banking', false],
    'fallback' => ['legacy_channel', false],
]);

test('payment retry preserves missing flow and provider failure responses', function (bool $mobile, bool $missingFlow) {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['payment_method' => 'online', 'payment_origin' => 'paymongo']);
    if (! $missingFlow) {
        PayMongoFlow::query()->create([
            'order_id' => $order->id, 'active_slot' => 'active', 'mode' => 'test', 'channel' => 'hosted_checkout',
            'status' => 'open', 'amount_minor' => 10000, 'currency' => 'PHP', 'merchant_cutoff_at' => now()->addHour(),
        ]);
    }
    $this->mock(StartHostedCheckout::class)->shouldReceive('execute')->times($missingFlow ? 0 : 1)->andThrow(new RuntimeException('Unavailable'));
    if ($mobile) {
        $this->withToken($customer->createToken('retry')->plainTextToken);
    } else {
        $this->actingAs($customer);
    }

    $this->postJson(route($mobile ? 'api.v1.orders.paymongo.retry' : 'orders.paymongo.retry', $order))
        ->assertAccepted()->assertExactJson(['message' => 'The online payment is being reconciled. Check this order again shortly.']);
})->with([false, true])->with([false, true]);

test('payment retry conceals foreign orders before invoking payment operations', function (bool $mobile) {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->create();
    $this->mock(StartHostedCheckout::class)->shouldNotReceive('execute');
    $this->mock(StartDirectQrPh::class)->shouldNotReceive('execute');
    $this->mock(RetryDirectOnlineBanking::class)->shouldNotReceive('execute');
    if ($mobile) {
        $this->withToken($customer->createToken('retry')->plainTextToken);
    } else {
        $this->actingAs($customer);
    }

    $this->postJson(route($mobile ? 'api.v1.orders.paymongo.retry' : 'orders.paymongo.retry', $order))->assertNotFound();
})->with([false, true]);

test('payment retry requires authentication', function (bool $mobile) {
    $this->postJson(route($mobile ? 'api.v1.orders.paymongo.retry' : 'orders.paymongo.retry', 1))->assertUnauthorized();
})->with([false, true]);

test('browser retries preserve QR order redirects and banking Inertia locations', function (bool $qrPh) {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['payment_method' => 'online', 'payment_origin' => 'paymongo']);
    PayMongoFlow::query()->create([
        'order_id' => $order->id, 'active_slot' => 'active', 'mode' => 'test', 'channel' => $qrPh ? 'direct_qrph' : 'direct_online_banking',
        'status' => 'open', 'amount_minor' => 10000, 'currency' => 'PHP', 'merchant_cutoff_at' => now()->addHour(),
    ]);
    if ($qrPh) {
        $this->mock(StartDirectQrPh::class)->shouldReceive('execute')->once();
    } else {
        $this->mock(RetryDirectOnlineBanking::class)->shouldReceive('execute')->once()->andReturn('https://payments.example/bank');
    }

    $response = $this->actingAs($customer)->withHeader('X-Inertia', 'true')->post(route('orders.paymongo.retry', $order));

    if ($qrPh) {
        $response->assertRedirect(route('orders.show', $order))->assertInertiaFlashMissing('toast');
    } else {
        $response->assertConflict()->assertHeader('X-Inertia-Location', 'https://payments.example/bank');
    }
})->with([false, true]);

test('browser payment retry keeps the saved order redirect', function (bool $failure) {
    $customer = User::factory()->customer()->create();
    $order = Order::factory()->for($customer)->create(['payment_method' => 'online', 'payment_origin' => 'paymongo']);
    PayMongoFlow::query()->create([
        'order_id' => $order->id, 'active_slot' => 'active', 'mode' => 'test', 'channel' => 'hosted_checkout',
        'status' => 'open', 'amount_minor' => 10000, 'currency' => 'PHP', 'merchant_cutoff_at' => now()->addHour(),
    ]);
    $mock = $this->mock(StartHostedCheckout::class)->shouldReceive('execute')->once();
    if ($failure) {
        $mock->andThrow(new RuntimeException('Unavailable'));
    } else {
        $mock->andReturn('https://payments.example/continue');
    }

    $this->actingAs($customer)->post(route('orders.paymongo.retry', $order))
        ->assertRedirect(route('orders.show', $order))
        ->assertInertiaFlash('toast', $failure
            ? ['type' => 'info', 'message' => 'The online payment is being reconciled. Check this order again shortly.']
            : ['type' => 'success', 'message' => 'Your secure payment is ready. Continue in the payment tab.']);
})->with([false, true]);
