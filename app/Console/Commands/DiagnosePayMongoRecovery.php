<?php

namespace App\Console\Commands;

use App\Models\PayMongoFlow;
use App\Models\PayMongoWebhookInbox;
use App\Services\PayMongo\DispatchPaymentRecovery;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('paymongo:diagnostics')]
#[Description('Report PayMongo recovery backlog and dispatch health')]
class DiagnosePayMongoRecovery extends Command
{
    public function handle(DispatchPaymentRecovery $dispatch): int
    {
        $pending = PayMongoWebhookInbox::query()->whereIn('status', ['received', 'unmatched']);
        $due = $dispatch->due(clone $pending);
        $aged = (clone $pending)->where('received_at', '<=', now()->subDay());
        $review = PayMongoWebhookInbox::query()->whereIn('status', ['unmatched_review', 'quarantined']);
        $exceptions = PayMongoFlow::query()->where('requires_attention', true);

        $this->table(['Metric', 'Count', 'Timestamp'], [
            ['Due inbox events', $due->count(), $due->min('received_at')],
            ['Pending inbox events older than 24 hours', $aged->count(), $aged->min('received_at')],
            ['Inbox events marked for review', $review->count(), $review->min('received_at')],
            ['Flows requiring attention', $exceptions->count(), $exceptions->min('exception_since')],
            ['Inbox dispatch failures', PayMongoWebhookInbox::query()->sum('dispatch_failures'), PayMongoWebhookInbox::query()->max('last_dispatch_failure_at')],
            ['Flow dispatch failures', PayMongoFlow::query()->sum('dispatch_failures'), PayMongoFlow::query()->max('last_dispatch_failure_at')],
        ]);

        return self::SUCCESS;
    }
}
