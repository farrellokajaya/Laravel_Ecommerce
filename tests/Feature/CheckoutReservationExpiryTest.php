<?php

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;

it('releases only expired reservations that have not started a Stripe request', function (
    bool $expired,
    bool $stripeRequestStarted,
    bool $shouldRelease
) {
    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 4,
    ]);

    $cartItem = $user->cartItems()->create([
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $order = new Order([
        'user_id' => $user->id,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'invoice_number' => 'INV-EXPIRY-TEST',
        'total_price' => 10,
        'payment_status' => 'pending',
        'status' => 'pending',
    ]);

    $order->checkout_attempt_id = (string) Str::uuid();
    $order->reservation_expires_at = $expired ? now()->subMinute() : now()->addMinutes(10);
    $order->stripe_request_started_at = $stripeRequestStarted ? now()->subMinutes(2) : null;
    $order->checkout_cart_snapshot = [
        ['cart_item_id' => $cartItem->id, 'quantity' => 1],
    ];
    $order->save();

    $item = new OrderItem();
    $item->product_id = $product->id;
    $item->product_title = $product->product_title;
    $item->quantity = 1;
    $item->unit_price = 10;
    $item->total_price = 10;
    $order->items()->save($item);

    $this->artisan('checkout:expire-reservations')
        ->expectsOutput($shouldRelease ? 'Released reservations: 1' : 'Released reservations: 0')
        ->assertSuccessful();

    $this->artisan('checkout:expire-reservations')
        ->expectsOutput('Released reservations: 0')
        ->assertSuccessful();

    $order->refresh();

    expect($order->payment_status)->toBe($shouldRelease ? 'expired' : 'pending');
    expect($order->reservation_expires_at === null)->toBe($shouldRelease);
    expect((int) $product->fresh()->product_quantity)->toBe($shouldRelease ? 5 : 4);
    expect($cartItem->fresh()->quantity)->toBe(1);
})->with([
    'expired before sending to Stripe' => [true, false, true],
    'expired after starting a Stripe request' => [true, true, false],
    'still active before sending to Stripe' => [false, false, false],
]);