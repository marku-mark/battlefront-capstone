<?php

namespace App\Services\PayMongo;

use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\PayMongoFlow;
use App\Services\Notifications\OrderNotificationPublisher;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class ReconcilePayMongoReturn
{
    public function refreshHosted(Order $order): void
    {
        if ($order->payment_origin !== 'paymongo' || $order->payment_status !== PaymentStatus::Pending
            || $order->status->value !== 'pending'
            || ! PayMongoFlow::query()->where('order_id', $order->id)->where('channel', 'hosted_checkout')
                ->where('active_slot', 'active')->whereNotNull('checkout_session_id')->exists()
            || ! Cache::add('paymongo-status-refresh:'.$order->id, true, 5)) {
            return;
        }

        try {
            $flow = PayMongoFlow::query()->where('order_id', $order->id)->where('active_slot', 'active')
                ->where('channel', 'hosted_checkout')->whereNotNull('checkout_session_id')->first();
            if ($flow !== null) {
                app(ObserveHostedCheckout::class)->execute($flow);
            }
        } catch (Throwable) {
            PayMongoFlow::query()->where('order_id', $order->id)->where('active_slot', 'active')
                ->where('channel', 'hosted_checkout')->where('status', 'open')
                ->update(['status' => 'reconciliation_required']);
        }
    }

    public function __construct(
        private readonly PayMongoClient $client,
        private readonly RecordPayMongoPayment $recordPayment,
        private readonly OrderNotificationPublisher $notifications,
    ) {}

    public function execute(Order $order): void
    {
        if ($order->payment_origin !== 'paymongo'
            || $order->payment_status !== PaymentStatus::Pending
            || $order->status->value === 'cancelled') {
            return;
        }

        $flow = PayMongoFlow::query()->where('order_id', $order->id)->where('active_slot', 'active')->latest('id')->first();

        if ($flow !== null) {
            PaymentRecovery::locked($order->id, fn () => $this->observeFlow($flow->refresh()));
        }
    }

    public function observeFlow(PayMongoFlow $flow): void
    {
        $recovery = app(PaymentRecovery::class);
        if ($recovery->isRateLimited($flow)) {
            return;
        }

        $providerReference = $flow->channel === 'hosted_checkout'
            ? $flow->checkout_session_id
            : $flow->payment_intent_id;

        if (! is_string($providerReference)) {
            $recovery->uncertain($flow, reason: 'missing_provider_reference');

            return;
        }

        $operation = $flow->operations()->create([
            'operation_id' => (string) Str::uuid(),
            'kind' => 'verify_return_status',
            'idempotency_key' => (string) Str::uuid(),
            'request_fingerprint' => hash('sha256', $flow->channel.':'.$providerReference),
            'status' => 'dispatched',
            'dispatched_at' => now(),
        ]);

        try {
            $resource = $flow->channel === 'hosted_checkout'
                ? $this->client->request()->get('/v1/checkout_sessions/'.$providerReference)->throw()->json('data')
                : ($flow->channel === 'direct_qrph'
                    ? $this->client->request()->get('/v1/payment_intents/'.$providerReference)->throw()->json('data')
                    : $this->client->ordersApiRequest()->get('/v1/payment_intents/'.$providerReference)->throw()->json('data'));

            if (! is_array($resource)
                || data_get($resource, 'id') !== $providerReference
                || data_get($resource, 'attributes.livemode') !== ($flow->mode === 'live')) {
                throw new RuntimeException('PayMongo returned an unverifiable payment status.');
            }

            $payments = data_get($resource, 'attributes.payments', []);
            $payments = is_array($payments) ? $payments : [];
            $paidPayments = collect($payments)
                ->filter(static fn (mixed $payment): bool => is_array($payment)
                    && data_get($payment, 'attributes.status') === 'paid');

            if ($paidPayments->isEmpty()) {
                if ($flow->channel === 'hosted_checkout') {
                    app(ObserveHostedCheckout::class)->execute($flow);
                } else {
                    $recovery->observed($flow, $flow->status === 'closed' ? 'closed' : 'awaiting');
                }
                $operation->update([
                    'status' => 'completed',
                    'provider_reference' => $providerReference,
                    'completed_at' => now(),
                ]);

                return;
            }

            if ($paidPayments->count() > 1) {
                $this->recordPayment->flagAnomaly($flow, $providerReference);
                $recovery->observed($flow, 'checking');
                $operation->update(['status' => 'unknown', 'next_check_at' => $flow->fresh()->next_check_at]);

                return;
            }

            $paid = $paidPayments->first();
            $attributes = data_get($paid, 'attributes', []);
            $payment = [
                'id' => data_get($paid, 'id'),
                'status' => data_get($attributes, 'status'),
                'amount' => data_get($attributes, 'amount'),
                'net_amount' => data_get($attributes, 'net_amount'),
                'currency' => data_get($attributes, 'currency'),
                'method' => data_get($attributes, 'source.type'),
            ];

            if (! is_string($payment['id']) || $payment['id'] === '' || ! is_int($payment['amount']) || ! is_string($payment['currency'])
                || ($payment['net_amount'] !== null && ! is_int($payment['net_amount']))
                || ($payment['method'] !== null && ! is_string($payment['method']))) {
                throw new RuntimeException('PayMongo returned incomplete payment details.');
            }

            $confirmed = $this->recordPayment->execute($flow, $payment, $this->notifications);
            if (! $confirmed || $flow->fresh()->requires_attention) {
                $recovery->observed($flow, $confirmed ? 'paid' : 'checking');
            }
            $operation->update([
                'status' => $confirmed ? 'completed' : 'unknown',
                'provider_reference' => $providerReference,
                'completed_at' => $confirmed ? now() : null,
                'next_check_at' => $confirmed ? null : $flow->fresh()->next_check_at,
            ]);
        } catch (Throwable $exception) {
            $operation->update(['status' => 'unknown', 'next_check_at' => now()->addMinute()]);
            $current = $flow->fresh();
            if ($current->recovery_failures === $flow->recovery_failures) {
                $recovery->uncertain($current, $exception);
            }
        }
    }
}
