<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;

it('backfills legacy orders while keeping orders without invoices separate', function () {
    $user = User::factory()->create();
    $invoiceNumber = 'INV-LEGACY-001';

    $legacyRows = [
        ['Book', 2, 10, $invoiceNumber],
        ['Pen', 1, 5, $invoiceNumber],
        ['Bag', 1, 30, null],
        ['Mug', 1, 8, null],
    ];

    foreach ($legacyRows as [$title, $quantity, $price, $invoice]) {
        $product = Product::create([
            'product_title' => $title,
            'product_prices' => $price,
            'product_quantity' => 5,
        ]);

        Order::create([
            'user_id' => $user->id,
            'product_id' => $product->id,
            'receiver_name' => 'Test Buyer',
            'receiver_address' => '123 Test Street',
            'receiver_phone' => '081234567890',
            'quantity' => $quantity,
            'unit_price' => $price,
            'total_price' => $quantity * $price,
            'payment_status' => 'paid',
            'status' => 'pending',
            'invoice_number' => $invoice,
        ]);
    }

    $migration = require database_path(
        'migrations/2026_11_30_071247_backfill_order_items_from_legacy_orders.php'
    );
    $migration->up();

    $this->assertDatabaseCount('orders', 3);
    $this->assertDatabaseCount('order_items', 4);

    $order = Order::where('invoice_number', $invoiceNumber)->sole();
    expect((float) $order->total_price)->toBe(25.0);
    expect($order->items()->count())->toBe(2);

    $this->assertDatabaseHas('order_items', [
        'order_id' => $order->id,
        'product_title' => 'Book',
        'quantity' => 2,
        'unit_price' => 10,
        'total_price' => 20,
    ]);

    $ordersWithoutInvoice = Order::whereNull('invoice_number')
        ->with('items')
        ->orderBy('id')
        ->get();

    expect($ordersWithoutInvoice)->toHaveCount(2)
        ->and($ordersWithoutInvoice[0]->items->sole()->product_title)->toBe('Bag')
        ->and((float) $ordersWithoutInvoice[0]->total_price)->toBe(30.0)
        ->and($ordersWithoutInvoice[1]->items->sole()->product_title)->toBe('Mug')
        ->and((float) $ordersWithoutInvoice[1]->total_price)->toBe(8.0);
});