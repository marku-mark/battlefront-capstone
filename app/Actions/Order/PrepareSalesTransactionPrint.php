<?php

namespace App\Actions\Order;

use App\Models\Order;
use App\Models\OrderItem;

class PrepareSalesTransactionPrint
{
    /**
     * @return array{
     *     reference: string, saleDate: string, fulfillmentMethod: string, paymentMethod: string,
     *     items: list<array{name: string, quantity: int, unitPrice: numeric-string, lineTotal: numeric-string}>,
     *     productSubtotal: numeric-string, deliveryFee: numeric-string, totalPaid: numeric-string
     * }
     */
    public function execute(Order $order): array
    {
        $sale = $order->sale()->first();
        abort_if($sale === null || ! $order->canPrintSalesTransaction(true), 404);

        $order->load([
            'items' => fn ($query) => $query->orderBy('id'),
            'items.product:id,name',
        ]);

        $items = $order->items->map(fn (OrderItem $item): array => [
            'name' => $item->purchasedProductName(),
            'quantity' => $item->quantity,
            'unitPrice' => $item->price_at_time,
            'lineTotal' => bcmul($item->price_at_time, (string) $item->quantity, 2),
        ]);

        $productSubtotal = $order->product_subtotal ?? ($items->isEmpty()
            ? bcsub($order->total_amount, $order->delivery_fee, 2)
            : $items->reduce(fn (string $subtotal, array $item): string => bcadd($subtotal, $item['lineTotal'], 2), '0.00'));

        return [
            'reference' => $order->reference,
            'saleDate' => $sale->sale_date->format('M j, Y'),
            'fulfillmentMethod' => $order->fulfillment_method->label(),
            'paymentMethod' => $order->payment_method->label(),
            'items' => $items->values()->all(),
            'productSubtotal' => $productSubtotal,
            'deliveryFee' => $order->delivery_fee,
            'totalPaid' => $order->total_amount,
        ];
    }
}
