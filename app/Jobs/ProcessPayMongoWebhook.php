<?php

namespace App\Jobs;

use App\Models\Order;
use App\Models\PayMongoFlow;
use App\Models\PayMongoWebhookInbox;
use App\Services\Notifications\OrderNotificationPublisher;
use App\Services\PayMongo\DispatchPaymentRecovery;
use App\Services\PayMongo\PaymentRecovery;
use App\Services\PayMongo\RecordPayMongoPayment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessPayMongoWebhook implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 30;

    /** Let the inbox scheduler recover if dispatch fails after the lock is acquired. */
    public int $uniqueFor = 300;

    public ?string $dispatchToken = null;

    public function __construct(public readonly int $inboxId, ?string $dispatchToken = null)
    {
        $this->dispatchToken = $dispatchToken;
    }

    public function uniqueId(): string
    {
        return $this->dispatchToken ?? (string) $this->inboxId;
    }

    public function handle(OrderNotificationPublisher $notifications, RecordPayMongoPayment $recordPayment): void
    {
        DB::transaction(function () use ($notifications, $recordPayment): void {
            $inbox = PayMongoWebhookInbox::query()->lockForUpdate()->find($this->inboxId);

            if ($inbox === null || $inbox->dispatch_token !== $this->dispatchToken) {
                return;
            }
            DispatchPaymentRecovery::release($inbox, $this->dispatchToken);
            if (! in_array($inbox->status, ['received', 'unmatched'], true)) {
                return;
            }

            $inbox->increment('attempts');

            if (! in_array($inbox->event_type, ['checkout_session.payment.paid', 'payment.paid', 'payment.failed', 'qrph.expired'], strict: true)) {
                $inbox->update(['status' => 'ignored', 'processed_at' => now()]);

                return;
            }

            $intentId = data_get($inbox->verified_data, 'attributes.payment_intent_id');
            $intentFlows = is_string($intentId) && $intentId !== ''
                ? PayMongoFlow::query()->where('mode', $inbox->mode)
                    ->where(fn ($query) => $query->where('payment_intent_id', $intentId)
                        ->orWhereHas('attempts', fn ($attempt) => $attempt->where('payment_intent_id', $intentId)))
                    ->limit(2)->get()->all()
                : [];
            $hostedSuccess = $inbox->event_type === 'checkout_session.payment.paid';
            $sessionId = $inbox->resource_id;
            $flow = $hostedSuccess
                ? (is_string($sessionId) && $sessionId !== '' ? PayMongoFlow::query()->where('mode', $inbox->mode)
                    ->where('channel', 'hosted_checkout')->where('checkout_session_id', $sessionId)->first() : null)
                : ($intentFlows[0] ?? null);

            if (count($intentFlows) > 1 || ($hostedSuccess && $intentFlows !== [] && $intentFlows[0]->id !== $flow?->id)) {
                $affected = $flow === null ? $intentFlows : [...$intentFlows, $flow];
                foreach (collect($affected)->unique('id')->sortBy('order_id') as $candidate) {
                    $recordPayment->flagAnomaly($candidate, $inbox->event_id);
                }
                $inbox->update(['status' => 'quarantined', 'processed_at' => now(), 'next_check_at' => null]);

                return;
            }

            if ($flow === null) {
                $this->unmatched($inbox);

                return;
            }

            if (Order::query()->lockForUpdate()->find($flow->order_id) === null) {
                $this->unmatched($inbox);

                return;
            }

            $flow = PayMongoFlow::query()->lockForUpdate()->findOrFail($flow->id);

            if (in_array($inbox->event_type, ['payment.failed', 'qrph.expired'], true)
                && ($flow->payment_id !== null || (is_string($intentId) && $flow->payment_intent_id !== $intentId))) {
                $inbox->update(['status' => 'processed', 'processed_at' => now()]);

                return;
            }
            $providerPayments = $this->providerPayments($inbox);
            $providerPayment = $providerPayments[0] ?? null;

            if ($flow->channel === 'hosted_checkout' && $flow->status !== 'paid'
                && in_array($inbox->event_type, ['payment.failed', 'qrph.expired'], true)) {
                if (! app(PaymentRecovery::class)->isRateLimited($flow)) {
                    $flow->update(['status' => 'reconciliation_required', 'next_check_at' => now()]);
                }
                app(DispatchPaymentRecovery::class)->flow($flow->id);
                $inbox->update(['status' => 'processed', 'processed_at' => now()]);

                return;
            }

            if ($inbox->event_type === 'qrph.expired') {
                if ($flow->channel === 'direct_qrph' && $flow->status !== 'paid') {
                    $flow->update([
                        'status' => 'awaiting_payment_method',
                        'qr_code_image_url' => null,
                        'qr_expires_at' => null,
                    ]);
                }
                $inbox->update(['status' => 'processed', 'processed_at' => now()]);

                return;
            }

            if ($inbox->event_type === 'payment.failed') {
                if (in_array($flow->channel, ['direct_online_banking', 'direct_qrph'], strict: true)
                    && is_string($providerPayment['id'] ?? null)
                    && $flow->status !== 'paid') {
                    $attempt = $flow->attempts()->where('payment_id', $providerPayment['id'])->first()
                        ?? $flow->attempts()->where('payment_intent_id', $intentId)->whereNull('payment_id')->latest('id')->first();
                    if ($attempt === null) {
                        $flow->update(['status' => 'reconciliation_required', 'checkout_url' => null]);
                    } else {
                        $attempt->update([
                            'payment_id' => $providerPayment['id'],
                            'status' => 'failed',
                            'completed_at' => now(),
                        ]);
                    }
                    if ($attempt !== null && (int) $attempt->attempt_number === (int) $flow->attempts()->max('attempt_number')) {
                        $flow->update(['status' => 'awaiting_payment_method', 'checkout_url' => null]);
                    }
                }
                $inbox->update(['status' => 'processed', 'processed_at' => now()]);

                return;
            }

            $paidPayments = collect($providerPayments)->filter(fn (array $payment): bool => ($payment['status'] ?? null) === 'paid');
            $paid = $paidPayments->first();

            if ($paid === null || $paidPayments->uniqueStrict()->count() > 1) {
                $recordPayment->flagAnomaly($flow, $inbox->event_id);
                $inbox->update(['status' => 'quarantined', 'processed_at' => now()]);

                return;
            }

            $paymentId = $paid['id'] ?? null;
            $amount = $paid['amount'] ?? null;
            $currency = $paid['currency'] ?? null;
            $netAmount = $paid['net_amount'] ?? null;
            $paymentMethod = $paid['method'] ?? null;

            if (! is_string($paymentId)
                || $paymentId === ''
                || ! is_int($amount)
                || ! is_string($currency)
                || ($netAmount !== null && ! is_int($netAmount))
                || ($paymentMethod !== null && ! is_string($paymentMethod))) {
                $recordPayment->flagAnomaly($flow, $inbox->event_id);
                $inbox->update(['status' => 'quarantined', 'processed_at' => now()]);

                return;
            }

            $payment = [
                'id' => $paymentId,
                'status' => 'paid',
                'amount' => $amount,
                'net_amount' => $netAmount,
                'currency' => $currency,
                'method' => $paymentMethod,
            ];

            if (! $recordPayment->execute($flow, $payment, $notifications)) {
                $inbox->update(['status' => 'quarantined', 'processed_at' => now()]);

                return;
            }

            $inbox->update(['status' => 'processed', 'processed_at' => now()]);
        }, attempts: 3);
    }

    public function failed(?Throwable $exception): void
    {
        $inbox = PayMongoWebhookInbox::query()->find($this->inboxId);
        if ($inbox !== null && $inbox->dispatch_token === $this->dispatchToken) {
            logger()->warning('PayMongo webhook worker failed', ['inbox_id' => $inbox->id, 'exception_class' => $exception === null ? null : $exception::class]);
        }
    }

    private function unmatched(PayMongoWebhookInbox $inbox): void
    {
        $deadline = $inbox->received_at->addDay();
        if ($deadline->lessThanOrEqualTo(now())) {
            $inbox->update(['status' => 'unmatched_review', 'next_check_at' => null]);

            return;
        }

        $minutes = [1, 5, 15, 60][min($inbox->attempts - 1, 3)];
        $inbox->update(['status' => 'unmatched', 'next_check_at' => min($deadline, now()->addMinutes($minutes))]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function providerPayments(PayMongoWebhookInbox $inbox): array
    {
        $payments = data_get($inbox->verified_data, 'attributes.payments', []);

        if (! is_array($payments)) {
            return [];
        }

        $normalizedPayments = [];

        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                continue;
            }

            $normalizedPayment = [];

            foreach ($payment as $key => $value) {
                if (is_string($key)) {
                    $normalizedPayment[$key] = $value;
                }
            }

            $normalizedPayments[] = $normalizedPayment;
        }

        return $normalizedPayments;
    }
}
