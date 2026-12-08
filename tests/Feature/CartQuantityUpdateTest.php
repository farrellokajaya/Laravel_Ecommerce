<?php

use App\Models\Product;
use App\Models\User;

beforeEach(function () {
    $this->buyer = User::factory()->create();
    $this->product = Product::create([
        'product_title' => 'Notebook',
        'product_prices' => 10,
        'product_quantity' => 5,
    ]);
    $this->cartItem = $this->buyer->cartItems()->create([
        'product_id' => $this->product->id,
        'quantity' => 2,
    ]);

    $this->cartPage = route('cartproduct');
    $this->updateUrl = route('cart.quantity.update', $this->cartItem->id);
});

it('updates the quantity and renders the new cart totals', function (
    int $quantity,
    string $subtotal,
    string $total
) {
    $otherProduct = Product::create([
        'product_title' => 'Pen',
        'product_prices' => 3,
        'product_quantity' => 5,
    ]);
    $this->buyer->cartItems()->create([
        'product_id' => $otherProduct->id,
        'quantity' => 1,
    ]);

    $this->actingAs($this->buyer)
        ->from($this->cartPage)
        ->patch($this->updateUrl, ['quantity' => $quantity])
        ->assertRedirect($this->cartPage)
        ->assertSessionHasNoErrors();

    expect($this->cartItem->fresh()->quantity)->toBe($quantity);
    expect($this->product->fresh()->product_quantity)->toBe(5);

    $this->get($this->cartPage)
        ->assertOk()
        ->assertSee('<span class="cart-subtotal">$' . $subtotal . '</span>', false)
        ->assertSee(
            '<div class="summary-row summary-total"><span>Total</span><strong>$' . $total . '</strong>',
            false
        );
})->with([
    'increase to the stock limit' => [5, '50.00', '53.00'],
    'decrease to one' => [1, '10.00', '13.00'],
]);

it('rejects invalid quantities and displays the error on the cart item', function (array $payload) {
    $this->actingAs($this->buyer)
        ->from($this->cartPage)
        ->patch($this->updateUrl, $payload)
        ->assertRedirect($this->cartPage)
        ->assertSessionHasErrorsIn('cartQuantity' . $this->cartItem->id, 'quantity');

    expect($this->cartItem->fresh()->quantity)->toBe(2);

    $this->get($this->cartPage)
        ->assertOk()
        ->assertSee('id="cart-quantity-error-' . $this->cartItem->id . '"', false);
})->with([
    'missing quantity' => [[]],
    'zero' => [['quantity' => '0']],
    'fractional quantity' => [['quantity' => '1.5']],
    'above available stock' => [['quantity' => '6']],
]);

it('returns not found when another buyer tries to update the cart item', function () {
    $otherBuyer = User::factory()->create();

    $this->actingAs($otherBuyer)
        ->patch($this->updateUrl, ['quantity' => 3])
        ->assertNotFound();

    expect($this->cartItem->fresh()->quantity)->toBe(2);
});