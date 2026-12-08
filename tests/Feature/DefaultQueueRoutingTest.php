<?php

use App\Events\OrderNotificationOccurred;
use App\Jobs\CheckExpoReceipt;
use App\Jobs\ProcessPayMongoWebhook;
use App\Jobs\RetryOrderNotifications;
use App\Jobs\SendExpoNotification;
use App\Jobs\SyncCatalogProjection;
use App\Jobs\SyncFaqProjection;
use App\Models\PayMongoWebhookInbox;
use App\Services\PayMongo\DispatchPaymentRecovery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Queue;

test('background jobs inherit the environment queue connection and default queue', function () {
    config(['queue.default' => 'cloud', 'queue.connections.cloud' => ['driver' => 'database', 'queue' => 'default']]);
    Queue::fake();
    $event = new OrderNotificationOccurred('queue-test', 'order.placed', 1, 1, 'ORDER-1', now()->toIso8601String());
    $jobs = [
        new CheckExpoReceipt(1),
        new SendExpoNotification(1),
        new RetryOrderNotifications($event),
        new SyncCatalogProjection(1),
        new SyncFaqProjection(1),
        new ProcessPayMongoWebhook(1),
    ];

    foreach ($jobs as $job) {
        dispatch($job);
    }

    foreach ($jobs as $job) {
        Queue::assertPushed($job::class, fn ($queuedJob) => $queuedJob->connection === null && $queuedJob->queue === null);
    }
});

test('scheduled webhook recovery sends due events to the configured default queue', function () {
    config(['queue.default' => 'database', 'queue.connections.database.queue' => 'background']);
    $this->freezeTime();
    $inbox = PayMongoWebhookInbox::query()->create([
        'mode' => 'test',
        'event_id' => 'evt_test_queue_recovery',
        'event_type' => 'payment.paid',
        'resource_id' => 'pay_test_queue_recovery',
        'verified_data' => [],
        'received_at' => now(),
    ]);
    $recovery = collect(app(Schedule::class)->events())->sole('description', 'paymongo-webhook-inbox-recovery');

    $recovery->run(app());

    $job = Queue::pop();
    expect($job?->resolveName())->toBe(ProcessPayMongoWebhook::class);
    expect($inbox->fresh()->next_check_at)->toBeNull()
        ->and($inbox->fresh()->dispatch_expires_at)->toBe(now()->addMinutes(5)->toDateTimeString());
});

test('scheduled webhook recovery waits for the pending job before retrying an inbox event', function () {
    config(['queue.default' => 'database']);
    $this->freezeTime();
    $inbox = PayMongoWebhookInbox::query()->create([
        'mode' => 'test',
        'event_id' => 'evt_test_delayed_worker',
        'event_type' => 'payment.paid',
        'resource_id' => 'pay_test_delayed_worker',
        'verified_data' => [],
        'received_at' => now(),
    ]);
    $recovery = collect(app(Schedule::class)->events())->sole('description', 'paymongo-webhook-inbox-recovery');
    app(DispatchPaymentRecovery::class)->inbox($inbox->id);

    $recovery->run(app());
    $this->travel(1)->minute();
    $recovery->run(app());

    $this->assertDatabaseCount('jobs', 1);

    Queue::pop()->fire();
    $this->assertDatabaseHas('paymongo_webhook_inbox', ['id' => $inbox->id, 'status' => 'unmatched']);

    $this->travel(1)->minute();
    $recovery->run(app());

    $this->assertDatabaseCount('jobs', 1);
    expect(Queue::pop()?->resolveName())->toBe(ProcessPayMongoWebhook::class);
});

test('pending PayMongo jobs for different inbox events can coexist', function () {
    config(['queue.default' => 'database']);

    ProcessPayMongoWebhook::dispatch(1);
    ProcessPayMongoWebhook::dispatch(2);

    $this->assertDatabaseCount('jobs', 2);
});

test('a PayMongo scheduler task can run again five minutes after an interrupted run', function (string $description) {
    config(['cache.default' => 'array']);
    $this->freezeTime();
    $task = collect(app(Schedule::class)->events())->sole('description', $description);
    expect($task->mutex->create($task))->toBeTrue();
    expect($task->shouldSkipDueToOverlapping())->toBeTrue();

    $this->travel(5)->minutes();

    expect($task->shouldSkipDueToOverlapping())->toBeFalse();
})->with(['paymongo-webhook-inbox-recovery', 'paymongo-overdue-order-reconciliation']);
