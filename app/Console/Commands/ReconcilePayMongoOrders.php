<?php

namespace App\Console\Commands;

use App\Models\PayMongoFlow;
use App\Services\PayMongo\DispatchPaymentRecovery;
use Illuminate\Console\Command;

class ReconcilePayMongoOrders extends Command
{
    protected $signature = 'paymongo:reconcile-overdue';

    protected $description = 'Recover due PayMongo payments and safely close overdue unpaid orders';

    public function handle(DispatchPaymentRecovery $dispatch): int
    {
        $flows = $dispatch->due(PayMongoFlow::query())
            ->whereIn('channel', ['hosted_checkout', 'direct_online_banking', 'direct_qrph'])
            ->where(function ($query): void {
                $query->where('requires_attention', true)
                    ->orWhere(function ($pending): void {
                        $pending->where('status', '!=', 'paid')
                            ->whereHas('order', fn ($order) => $order->where('status', 'pending')->where('payment_status', 'pending'));
                    });
            })
            ->orderBy('next_check_at')->orderBy('id')->limit(100)->pluck('id');

        $flows->each($dispatch->flow(...));

        return self::SUCCESS;
    }
}
