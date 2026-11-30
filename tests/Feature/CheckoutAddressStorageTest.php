<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;

it('stores the complete receiver address', function (int $length) {
    $user = User::factory()->create();
    $product = Product::create(['product_title' => 'Produk uji']);
    $address = str_repeat('A', $length -1) . 'Z';

    $order = Order::create([
        'user_id' => $user->id,
        'product_id' => $product->id,
        'receiver_phone' => '081234567890',
        'receiver_address' => $address,
    ]);

    expect($order->fresh()->receiver_address)->toBe($address);
})->with([
    'batas_lama' => [255],
    'melewati batas lama' => [256],
    'batas baru' => [500],
]);

it('rejects a 501-character address before contacting Stripe', function ()
{
    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Produk uji',
        'product_prices' => 10,
        'product_quantity' => 1,
    ]);

    $user->cartItems()->create([
        'product_id' => $product->id,
        'quantity' => 1,
    ]);

    $stripeClient = Mockery::mock(\Stripe\HttpClient\ClientInterface::class);
    $stripeClient->shouldNotReceive('request');

    $previousClient = \Stripe\ApiRequestor::httpClient();\Stripe\ApiRequestor::setHttpClient($stripeClient);

    try {
        $response = $this->actingAs($user)->postJson(route('checkout.payment'), [
            'receiver_name' => 'Pembeli Uji',
            'receiver_address' => str_repeat('A', 501),
            'receiver_phone' => '091234567890',
            'stripeToken' => 'token-uji',
        ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['receiver_address']);

        $this->assertDatabaseCount('orders', 0);
    } finally {
        \Stripe\ApiRequestor::setHttpClient($previousClient);
    }
});
