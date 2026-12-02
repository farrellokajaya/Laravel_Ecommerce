<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use App\Models\OrderItem;
use Illuminate\Support\Str;

it('settles signed Stripe charge events only once', function (bool $isPaid) {
    $secret = 'whsec_test_checkout';
    config(['services.stripe.webhook_secret' => $secret]);

    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 4,
    ]);

    $cartItem = $user->cartItems()->create([
        'product_id' => $product->id,
        'quantity' => 3,
    ]);

    $order = new Order([
        'user_id' => $user->id,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'invoice_number' => 'INV-WEBHOOK-TEST',
        'total_price' => 10,
        'payment_status' => 'pending',
        'status' => 'pending',
    ]);

    $order->checkout_attempt_id = (string) Str::uuid();
    $order->reservation_expires_at = now()->addMinutes(30);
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

    $chargeStatus = $isPaid ? 'succeeded' : 'failed';

    $event = [
        'id' => 'evt_test_checkout_succeeded',
        'object' => 'event',
        'type' => 'charge.' . $chargeStatus,
        'data' => [
            'object' => [
                'id' => 'ch_test_checkout',
                'object' => 'charge',
                'status' => $chargeStatus,
                'paid' => $isPaid,
                'captured' => $isPaid,
                'amount' => 1000,
                'amount_captured' => $isPaid ? 1000 : 0,
                'currency' => 'usd',
                'metadata' => [
                    'checkout_attempt_id' => $order->checkout_attempt_id,
                    'invoice_number' => $order->invoice_number,
                    'user_id' => (string) $user->id,
                ],
            ],
        ],
    ];

    $sendWebhook = function (array $event, string $signingSecret) {
        $body = json_encode($event, JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $signingSecret);

        return $this->call('POST', route('webhooks.stripe'), [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ], $body);
    };

    $sendWebhook($event, 'whsec_wrong_test_key')->assertStatus(400);
    expect($order->fresh()->payment_status)->toBe('pending');

    $mismatchedEvent = $event;
    $mismatchedEvent['id'] = 'evt_test_checkout_wrong_amount';
    $mismatchedEvent['data']['object']['amount'] = 900;
    $mismatchedEvent['data']['object']['amount_captured'] = 900;

    $sendWebhook($mismatchedEvent, $secret)->assertNoContent();
    expect($order->fresh()->payment_status)->toBe('pending');

    $expectedCartQuantity = $isPaid ? 2 : 3;
    $expectedStock = $isPaid ? 4 : 5;

    for ($delivery = 0; $delivery < 2; $delivery++) {
        $sendWebhook($event, $secret)->assertNoContent();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_status' => $isPaid ? 'paid' : 'failed',
            'stripe_payment_id' => $isPaid ? 'ch_test_checkout' : null,
            'reservation_expires_at' => null,
        ]);

        expect($cartItem->fresh()->quantity)->toBe($expectedCartQuantity);
        expect((int) $product->fresh()->product_quantity)->toBe($expectedStock);
    }
})->with([
    'successful charge' => [true],
    'failed charge' => [false],
]);