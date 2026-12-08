<?php

namespace App\Services\PayMongo;

use App\Jobs\ProcessPayMongoWebhook;
use App\Jobs\ReconcilePayMongoOrder;
use App\Models\PayMongoFlow;
use App\Models\PayMongoWebhookInbox;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class DispatchPaymentRecovery
{
    /**
     * @template T of PayMongoFlow|PayMongoWebhookInbox
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    public function due(Builder $query): Builder
    {
        return $query->where(fn (Builder $query) => $query->whereNull('next_check_at')->orWhere('next_check_at', '<=', now()))
            ->where(fn (Builder $query) => $query->whereNull('dispatch_expires_at')->orWhere('dispatch_expires_at', '<=', now()));
    }

    public function inbox(int $id): void
    {
        $this->enqueue(PayMongoWebhookInbox::class, $id);
    }

    public function flow(int $id): void
    {
        $this->enqueue(PayMongoFlow::class, $id);
    }

    /** @param class-string<PayMongoFlow|PayMongoWebhookInbox> $model */
    private function enqueue(string $model, int $id): void
    {
        DB::afterCommit(function () use ($model, $id): void {
            $token = (string) Str::uuid();
            $inbox = $model === PayMongoWebhookInbox::class;
            try {
                $query = $inbox
                    ? $this->due(PayMongoWebhookInbox::query()->whereIn('status', ['received', 'unmatched']))
                    : $this->due(PayMongoFlow::query());
                $query->whereKey($id);
                if ($query->update(['dispatch_token' => $token, 'dispatch_expires_at' => now()->addMinutes(5)]) === 0) {
                    return;
                }

                Bus::dispatch($inbox ? new ProcessPayMongoWebhook($id, $token) : new ReconcilePayMongoOrder($id, $token));
            } catch (Throwable $exception) {
                // Leave the claim to expire because the broker might have accepted the dispatch.
                rescue(fn () => $model::query()->whereKey($id)->where('dispatch_token', $token)
                    ->increment('dispatch_failures', 1, ['last_dispatch_failure_at' => now()]), report: false);
                logger()->warning('PayMongo recovery dispatch failed', [
                    'work' => $inbox ? 'webhook' : 'flow',
                    'record_id' => $id,
                    'exception_class' => $exception::class,
                ]);
            }
        });
    }

    public static function release(PayMongoFlow|PayMongoWebhookInbox $record, ?string $token): void
    {
        if ($token !== null) {
            $record->newQuery()->whereKey($record->getKey())->where('dispatch_token', $token)
                ->update(['dispatch_token' => null, 'dispatch_expires_at' => null]);
        }
    }
}
