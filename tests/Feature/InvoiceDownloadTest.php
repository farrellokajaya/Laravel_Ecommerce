<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;

it('returns 404 when another buyer requests a paid invoice', function () {
    $owner = User::factory()->create();
    $otherBuyer = User::factory()->create();

    $product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 4,
    ]);

    $order = Order::create([
        'user_id' => $owner->id,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'invoice_number' => 'INV-ACCESS-TEST',
        'total_price' => 10,
        'payment_status' => 'paid',
        'status' => 'pending',
    ]);

    $item = new OrderItem();
    $item->product_id = $product->id;
    $item->product_title = $product->product_title;
    $item->quantity = 1;
    $item->unit_price = 10;
    $item->total_price = 10;
    $order->items()->save($item);

    $invoiceUrl = route('invoice.download', [
        'invoiceNumber' => $order->invoice_number,
    ]);

    $this->actingAs($owner)
        ->get($invoiceUrl)
        ->assertOk()
        ->assertDownload($order->invoice_number . '.pdf');

    $this->actingAs($otherBuyer)
        ->get($invoiceUrl)
        ->assertNotFound();
});
