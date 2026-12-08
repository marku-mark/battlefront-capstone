<?php

namespace App\Actions\PayMongo;

use App\Models\PayMongoWebhookInbox;
use App\Services\PayMongo\DispatchPaymentRecovery;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class RecordPayMongoWebhook
{
    /** @param array<string, mixed> $event */
    public function execute(array $event): bool
    {
        try {
            $inbox = DB::transaction(fn (): PayMongoWebhookInbox => PayMongoWebhookInbox::query()->create([
                ...$event,
                'received_at' => now(),
                'next_check_at' => now(),
            ]));
        } catch (UniqueConstraintViolationException $exception) {
            if (PayMongoWebhookInbox::query()->where('mode', $event['mode'])->where('event_id', $event['event_id'])->exists()) {
                return false;
            }

            throw $exception;
        }

        app(DispatchPaymentRecovery::class)->inbox($inbox->id);

        return true;
    }
}
