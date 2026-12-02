<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Str;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Stripe;

it('charges only once when the same checkout attempt is submitted again', function () {
    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 5,
    ]);
    $cartItem = ['product_id' => $product->id, 'quantity' => 1];
    $user->cartItems()->create($cartItem);

    $checkoutPage = $this->actingAs($user)->get(route('checkout'))->assertOk();
    $attemptId = $checkoutPage->viewData('checkoutAttemptId');

    expect(Str::isUuid($attemptId))->toBeTrue();

    $this->get(route('checkout'))
        ->assertOk()
        ->assertViewHas('checkoutAttemptId', $attemptId)
        ->assertSee('name="checkout_attempt_id" value="' . $attemptId . '"', false);

    $payload = [
        'checkout_attempt_id' => $attemptId,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'stripeToken' => 'tok_test',
    ];

    $previousClient = ApiRequestor::httpClient();
    $previousKey = Stripe::getApiKey();
    $chargeRequests = 0;
    $reservationAtStripe = null;

    $stripeClient = Mockery::mock(ClientInterface::class);
    $stripeClient->shouldReceive('request')->andReturnUsing(function () use (
        &$chargeRequests,
        &$reservationAtStripe,
        $payload,
        $product
    ) {
        $chargeRequests++;

        $order = Order::where('checkout_attempt_id', $payload['checkout_attempt_id'])->first();

        $reservationAtStripe = [
            'payment_status' => $order?->payment_status,
            'expires_at' => $order?->reservation_expires_at,
            'stock' => (int) $product->fresh()->product_quantity,
            'stripe_request_started_at' => $order?->stripe_request_started_at,
        ];

        return [
            json_encode([
                'id' => "ch_test_retry_{$chargeRequests}",
                'object' => 'charge',
                'paid' => true,
            ], JSON_THROW_ON_ERROR),
            200,
            [],
        ];
    });

    config(['services.stripe.secret' => 'sk_test_placeholder']);
    ApiRequestor::setHttpClient($stripeClient);

    try {
        $this->actingAs($user)->post(route('checkout.payment'), $payload)->assertRedirect();
        $this->assertDatabaseCount('orders', 1);

        $newCartItem = $user->cartItems()->create($cartItem);
        $this->post(route('checkout.payment'), $payload);
    } finally {
        ApiRequestor::setHttpClient($previousClient);
        Stripe::setApiKey($previousKey);
    }

    expect($chargeRequests)->toBe(1);
    $this->assertDatabaseCount('orders', 1);
    $this->assertDatabaseHas('product_carts', ['id' => $newCartItem->id]);
    $this->assertDatabaseCount('product_carts', 1);
    expect($reservationAtStripe['payment_status'])->toBe('pending');
    expect($reservationAtStripe['expires_at'])->not->toBeNull();
    expect($reservationAtStripe['stripe_request_started_at'])->not->toBeNull();
    expect($reservationAtStripe['stock'])->toBe(4);
});

it('recovers a paid checkout through a webhook after local finalization fails', function () {
    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 5,
    ]);
    $cartItem = $user->cartItems()->create([
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $checkout = $this->actingAs($user)->get(route('checkout'))->assertOk();
    $payload = [
        'checkout_attempt_id' => $checkout->viewData('checkoutAttemptId'),
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'stripeToken' => 'tok_test',
    ];

    $exceptions = \Illuminate\Support\Facades\Exceptions::fake();
    $writeFailure = new RuntimeException('Simulated checkout finalization write failure.');
    $failNextPaidWrite = true;

    Order::updating(function (Order $order) use ($writeFailure, &$failNextPaidWrite) {
        if ($failNextPaidWrite && $order->payment_status === 'paid') {
            $failNextPaidWrite = false;

            throw $writeFailure;
        }
    });

    $secret = 'whsec_test_checkout_recovery';
    config([
        'services.stripe.secret' => 'sk_test_placeholder',
        'services.stripe.webhook_secret' => $secret,
    ]);

    $charge = null;
    $stripeClient = Mockery::mock(ClientInterface::class);
    $stripeClient->shouldReceive('request')->once()->andReturnUsing(
        function ($method, $url, $headers, array $params) use (&$charge) {
            $charge = [
                'id' => 'ch_test_checkout_recovery',
                'object' => 'charge',
                'status' => 'succeeded',
                'paid' => true,
                'captured' => true,
                'amount' => $params['amount'],
                'amount_captured' => $params['amount'],
                'currency' => $params['currency'],
                'metadata' => $params['metadata'],
            ];

            return [json_encode($charge, JSON_THROW_ON_ERROR), 200, []];
        }
    );

    $previousClient = ApiRequestor::httpClient();
    $previousKey = Stripe::getApiKey();
    ApiRequestor::setHttpClient($stripeClient);

    try {
        $this->post(route('checkout.payment'), $payload)
            ->assertRedirect(route('cartproduct'))
            ->assertSessionHas('cart_message', 'Your payment is being verified.');

        $exceptions->assertReported(
            fn (RuntimeException $exception) => $exception === $writeFailure
        );

        $order = Order::where('checkout_attempt_id', $payload['checkout_attempt_id'])->sole();

        expect($order->payment_status)->toBe('pending');
        expect($order->stripe_payment_id)->toBeNull();
        expect($order->stripe_request_started_at)->not->toBeNull();
        expect($cartItem->fresh()->quantity)->toBe(1);
        expect((int) $product->fresh()->product_quantity)->toBe(4);

        $this->post(route('checkout.payment'), $payload)
            ->assertRedirect(route('cartproduct'))
            ->assertSessionHas('cart_message', 'Your payment is being verified.');

        $cartItem->increment('quantity');

        $body = json_encode([
            'id' => 'evt_test_checkout_recovery',
            'object' => 'event',
            'type' => 'charge.succeeded',
            'data' => ['object' => $charge],
        ], JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256', "{$timestamp}.{$body}", $secret);
        $server = [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$timestamp},v1={$signature}",
        ];

        for ($delivery = 0; $delivery < 2; $delivery++) {
            $this->call('POST', route('webhooks.stripe'), [], [], [], $server, $body)
                ->assertNoContent();

            $this->assertDatabaseHas('orders', [
                'id' => $order->id,
                'payment_status' => 'paid',
                'stripe_payment_id' => $charge['id'],
                'reservation_expires_at' => null,
            ]);
            expect($cartItem->fresh()->quantity)->toBe(1);
            expect((int) $product->fresh()->product_quantity)->toBe(4);
        }

        $this->assertDatabaseCount('orders', 1);
    } finally {
        ApiRequestor::setHttpClient($previousClient);
        Stripe::setApiKey($previousKey);
    }
});