<?php

use App\Actions\PayMongo\RecordPayMongoWebhook;
use App\Jobs\ProcessPayMongoWebhook;
use App\Models\PayMongoWebhookInbox;
use App\Services\PayMongo\DispatchPaymentRecovery;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Queue;

function payMongoInboxEvent(): array
{
    return [
        'mode' => 'test',
        'event_id' => 'evt_queue_recovery',
        'event_type' => 'checkout_session.payment.paid',
        'resource_id' => 'cs_queue_recovery',
        'verified_data' => [],
    ];
}

function runPayMongoInboxSchedule(): void
{
    collect(app(Schedule::class)->events())->sole('description', 'paymongo-webhook-inbox-recovery')->run(app());
}

test('an inbox event survives a failed queue dispatch and the scheduler delivers it after the claim expires', function () {
    $this->freezeTime();
    Bus::partialMock()->shouldReceive('dispatch')->once()->with(Mockery::type(ProcessPayMongoWebhook::class))
        ->andThrow(new RuntimeException('Queue unavailable'));

    expect(app(RecordPayMongoWebhook::class)->execute(payMongoInboxEvent()))->toBeTrue();
    $inbox = PayMongoWebhookInbox::query()->sole();
    expect($inbox->status)->toBe('received')->and($inbox->dispatch_failures)->toBe(1);
    expect(app(RecordPayMongoWebhook::class)->execute(payMongoInboxEvent()))->toBeFalse();

    Bus::fake([ProcessPayMongoWebhook::class]);
    runPayMongoInboxSchedule();
    Bus::assertNothingDispatched();
    $this->travel(5)->minutes();
    runPayMongoInboxSchedule();
    Bus::assertDispatchedTimes(ProcessPayMongoWebhook::class, 1);
    expect($inbox->fresh()->dispatch_token)->not->toBe($inbox->dispatch_token);
});

test('a stale webhook delivery cannot process or clear a replacement claim', function () {
    config(['queue.default' => 'database']);
    $this->freezeTime();
    app(RecordPayMongoWebhook::class)->execute(payMongoInboxEvent());
    $inbox = PayMongoWebhookInbox::query()->sole();
    $original = Queue::pop();

    $this->travel(5)->minutes();
    runPayMongoInboxSchedule();
    app(DispatchPaymentRecovery::class)->inbox($inbox->id);
    $queued = $inbox->fresh();
    $this->assertDatabaseCount('jobs', 2);
    $original->fire();
    expect($inbox->fresh()->dispatch_token)->toBe($queued->dispatch_token)
        ->and($inbox->fresh()->attempts)->toBe(0);
    Queue::pop()->fire();
    expect($inbox->fresh()->dispatch_token)->toBeNull()
        ->and($inbox->fresh()->attempts)->toBe(1);
});

test('unmatched webhooks back off and remain available for review after one day', function () {
    config(['queue.default' => 'database']);
    $this->freezeTime();
    app(RecordPayMongoWebhook::class)->execute(payMongoInboxEvent());
    $inbox = PayMongoWebhookInbox::query()->sole();

    foreach ([1, 5, 15, 60] as $minutes) {
        Queue::pop()->fire();
        expect($inbox->fresh()->next_check_at)->toBe(now()->addMinutes($minutes)->toDateTimeString());
        $this->travel($minutes)->minutes();
        runPayMongoInboxSchedule();
    }

    $this->travel(24)->hours();
    Queue::pop()->fire();
    runPayMongoInboxSchedule();
    expect($inbox->fresh()->status)->toBe('unmatched_review')
        ->and($inbox->fresh()->next_check_at)->toBeNull();
    $this->assertDatabaseCount('jobs', 0);

    $this->artisan('paymongo:diagnostics')->expectsOutputToContain('Inbox events marked for review')
        ->doesntExpectOutputToContain($inbox->event_id)->assertSuccessful();
});
