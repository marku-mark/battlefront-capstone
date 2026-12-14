<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Sale;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

test('order staff can reprint the original sale with saved amounts after a return', function () {
    $staff = User::factory()->administrator()->create([
        'administration_role_id' => DB::table('administration_roles')->where('code', 'staff')->value('id'),
    ]);
    $order = Order::factory()->withDeliverySnapshot(subtotal: '240.00')->create([
        'status' => OrderStatus::Completed,
        'payment_status' => PaymentStatus::Verified,
        'delivery_base_fee' => '60.00',
        'handling_surcharge' => '0.00',
        'delivery_fee' => '60.00',
        'total_amount' => '300.00',
        'delivery_address' => 'Private address for delivery',
    ]);
    $sale = Sale::factory()->for($order)->create(['sale_date' => '2026-11-05', 'amount' => '240.00'])->refresh();
    $product = Product::factory()->create(['name' => 'Renamed in the catalog', 'price' => '900.00']);
    $item = OrderItem::factory()->for($order)->for($product)->create([
        'product_name_at_time' => 'Keyboard <Original>',
        'price_at_time' => '120.00',
        'acquisition_cost_at_time' => '91.00',
        'quantity' => 2,
    ]);
    $returnId = DB::table('customer_returns')->insertGetId([
        'order_id' => $order->id, 'requester_id' => $staff->id, 'status' => 'accepted', 'reason' => 'Accepted return',
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('customer_return_items')->insert([
        'customer_return_id' => $returnId, 'order_item_id' => $item->id,
        'quantity' => 1, 'condition' => 'opened', 'sales_return_amount' => '120.00',
    ]);
    DB::table('customer_refunds')->insert([
        'customer_return_id' => $returnId, 'approved_by' => $staff->id,
        'approved_amount' => '120.00', 'paid_amount' => '120.00',
        'created_at' => now(), 'updated_at' => now(),
    ]);

    $this->actingAs($staff)->get(route('administration.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('order.can_print_sales_transaction', true));

    $url = route('administration.orders.sales-transaction.print', $order);
    config(['security.csp_enforce' => true]);
    $response = $this->get($url)->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSeeInOrder([
            'Sales Transaction', $order->reference, 'Nov 5, 2026', 'Delivery', 'GCash', 'Keyboard <Original>',
            '₱120.00', '₱240.00', 'Product subtotal', '₱240.00', 'Delivery fee', '₱60.00',
            'Original total paid', '₱300.00',
        ])
        ->assertSee('window.print()', false)
        ->assertSee('data-print-document', false)
        ->assertDontSee('onclick=', false)
        ->assertDontSee('Keyboard <Original>', false)
        ->assertDontSee('Renamed in the catalog')
        ->assertDontSee('Private address for delivery')
        ->assertDontSee($order->contact_number)
        ->assertDontSee($order->payment_proof_path)
        ->assertDontSee('₱91.00');

    preg_match("/script-src [^;]*'nonce-([a-zA-Z0-9]+)'/", $response->headers->get('Content-Security-Policy'), $matches);
    $response->assertSee('<script nonce="'.$matches[1].'">', false);

    $stripNonce = static fn (string $html): string => preg_replace('/ nonce="[a-zA-Z0-9]+"/', '', $html);
    expect($stripNonce($this->get($url)->assertOk()->getContent()))->toBe($stripNonce($response->getContent()));
    $this->assertDatabaseCount('sales', 1);
    expect($sale->fresh()->getAttributes())->toBe($sale->getAttributes());
});

test('legacy sales print using saved order totals and available purchase details', function (bool $hasItems) {
    $order = Order::factory()->delivery()->paidWithMaya()->create([
        'status' => OrderStatus::Completed,
        'payment_status' => PaymentStatus::Verified,
        'product_subtotal' => null,
        'total_amount' => '67.00',
    ]);
    Sale::factory()->for($order)->create(['amount' => '67.00']);
    if ($hasItems) {
        $product = Product::factory()->create(['name' => 'Legacy mouse']);
        OrderItem::factory()->for($order)->for($product)->create([
            'product_name_at_time' => null, 'quantity' => 2, 'price_at_time' => '33.50',
        ]);
        $product->delete();
    }

    $this->actingAs(User::factory()->administrator()->create())
        ->get(route('administration.orders.sales-transaction.print', $order))
        ->assertOk()
        ->assertSee($hasItems ? 'Legacy mouse' : 'Item details unavailable for this sale.')
        ->assertSeeInOrder(['Product subtotal', '₱67.00', 'Original total paid', '₱67.00'])
        ->assertDontSee('Delivery fee');
})->with(['with items' => [true], 'without items' => [false]]);

test('ineligible orders do not expose the print action or document', function (OrderStatus $status, PaymentStatus $payment, bool $recordedSale) {
    $order = Order::factory()->create(['status' => $status, 'payment_status' => $payment]);
    if ($recordedSale) {
        Sale::factory()->for($order)->create();
    }

    $this->actingAs(User::factory()->administrator()->create())
        ->get(route('administration.orders.show', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('order.can_print_sales_transaction', false));
    $this->get(route('administration.orders.sales-transaction.print', $order))->assertNotFound();
})->with([
    'pending' => [OrderStatus::Pending, PaymentStatus::Verified, true],
    'processing' => [OrderStatus::Processing, PaymentStatus::Verified, true],
    'cancelled' => [OrderStatus::Cancelled, PaymentStatus::Verified, true],
    'unverified' => [OrderStatus::Completed, PaymentStatus::Pending, true],
    'missing sale' => [OrderStatus::Completed, PaymentStatus::Verified, false],
]);

test('guests, customers, and staff without order access cannot print sales', function () {
    $sale = Sale::factory()->create();
    $url = route('administration.orders.sales-transaction.print', $sale->order);
    $owner = User::factory()->administrator()->create();
    $staff = User::factory()->administrator()->create([
        'administration_role_id' => DB::table('administration_roles')->where('code', 'staff')->value('id'),
    ]);

    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($sale->order->user)->get($url)->assertForbidden();
    $this->actingAs($owner)->put(route('administration.team.permissions.update', 'staff'), ['edit_version' => 1])
        ->assertSessionHasNoErrors();
    $this->actingAs($staff)->get($url)->assertForbidden();
});
