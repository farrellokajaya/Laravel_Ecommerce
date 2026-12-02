<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Stripe;

it('lets only one buyer reserve and pay for the last unit', function () {
    $firstBuyer = User::factory()->create();
    $secondBuyer = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Last notebook',
        'product_prices' => 10,
        'product_quantity' => 1,
    ]);

    $cartItem = ['product_id' => $product->id, 'quantity' => 1];
    $firstBuyer->cartItems()->create($cartItem);
    $secondCartItem = $secondBuyer->cartItems()->create($cartItem);

    $delivery = [
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
    ];

    $firstPayload = $delivery + [
        'checkout_attempt_id' => (string) Str::uuid(),
        'stripeToken' => 'tok_test_first',
    ];

    $secondPayload = $delivery + [
        'checkout_attempt_id' => (string) Str::uuid(),
        'stripeToken' => 'tok_test_second',
    ];

    $previousClient = ApiRequestor::httpClient();
    $previousKey = Stripe::getApiKey();
    $stripeRequests = 0;
    $secondResponse = null;

    $stripeClient = Mockery::mock(ClientInterface::class);
    $stripeClient->shouldReceive('request')->andReturnUsing(function () use (
        &$stripeRequests,
        &$secondResponse,
        $firstBuyer,
        $secondBuyer,
        $secondPayload
    ) {
        $stripeRequests++;

        if ($stripeRequests === 1) {
            try {
                $secondResponse = $this->actingAs($secondBuyer)
                    ->post(route('checkout.payment'), $secondPayload);
            } finally {
                $this->actingAs($firstBuyer);
            }
        }

        return [
            '{"id":"ch_test_last_unit","object":"charge","paid":true}',
            200,
            [],
        ];
    });

    config(['services.stripe.secret' => 'sk_test_placeholder']);
    ApiRequestor::setHttpClient($stripeClient);

    try {
        $firstResponse = $this->actingAs($firstBuyer)
            ->post(route('checkout.payment'), $firstPayload);
    } finally {
        ApiRequestor::setHttpClient($previousClient);
        Stripe::setApiKey($previousKey);
    }

    expect($stripeRequests)->toBe(1);
    expect($secondResponse)->not->toBeNull();
    $secondResponse->assertRedirect(route('cartproduct'));

    $this->assertDatabaseCount('orders', 1);
    $order = Order::sole();

    expect($order->user_id)->toBe($firstBuyer->id);
    expect($order->payment_status)->toBe('paid');
    $firstResponse->assertRedirect(route('payment.success', [
        'invoiceNumber' => $order->invoice_number,
    ]));

    expect((int) $product->fresh()->product_quantity)->toBe(0);
    $this->assertDatabaseHas('product_carts', [
        'id' => $secondCartItem->id,
        'quantity' => 1,
    ]);
});