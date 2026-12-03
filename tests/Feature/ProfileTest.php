<?php

use App\Models\User;
use App\Models\OrderItem;
use App\Models\Product;

test('profile page is displayed', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->get('/profile');

    $response->assertOk();
});

test('profile information can be updated', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $user->refresh();

    $this->assertSame('Test User', $user->name);
    $this->assertSame('test@example.com', $user->email);
    $this->assertNull($user->email_verified_at);
});

test('email verification status is unchanged when the email address is unchanged', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->patch('/profile', [
            'name' => 'Test User',
            'email' => $user->email,
        ]);

    $response
        ->assertSessionHasNoErrors()
        ->assertRedirect('/profile');

    $this->assertNotNull($user->refresh()->email_verified_at);
});

test('deleting an account retains a delivered paid order and its line item', function () {
    $user = User::factory()->create();
    $product = Product::create([
        'product_title' => 'Book',
        'product_prices' => 10,
        'product_quantity' => 5,
    ]);

    $order = $user->orders()->create([
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'invoice_number' => 'INV-RETAINED-SALE',
        'payment_status' => 'paid',
        'status' => 'delivered',
        'total_price' => 10,
    ]);

    $item = new OrderItem();
    $item->product_id = $product->id;
    $item->product_title = 'Book';
    $item->quantity = 1;
    $item->unit_price = 10;
    $item->total_price = 10;
    $order->items()->save($item);

    $this->actingAs($user)
        ->delete('/profile', ['password' => 'password'])
        ->assertSessionHasNoErrors()
        ->assertRedirect('/');

    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['id' => $user->id]);

    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'user_id' => null,
        'receiver_name' => null,
        'receiver_address' => null,
        'receiver_phone' => null,
        'invoice_number' => 'INV-RETAINED-SALE',
        'payment_status' => 'paid',
        'status' => 'delivered',
        'total_price' => 10,
    ]);

    $this->assertDatabaseHas('order_items', [
        'id' => $item->id,
        'order_id' => $order->id,
        'product_title' => 'Book',
        'total_price' => 10,
    ]);

    $this->assertDatabaseHas('products', ['id' => $product->id]);
});


test('correct password must be provided to delete account', function () {
    $user = User::factory()->create();

    $response = $this
        ->actingAs($user)
        ->from('/profile')
        ->delete('/profile', [
            'password' => 'wrong-password',
        ]);

    $response
        ->assertSessionHasErrorsIn('userDeletion', 'password')
        ->assertRedirect('/profile');

    $this->assertNotNull($user->fresh());

    $this->get('/profile')
        ->assertOk()
        ->assertSeeText(__('validation.current_password'));
});

test('account deletion waits for a pending checkout to be resolved', function () {
    $user = User::factory()->create();

    $order = $user->orders()->make([
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'payment_status' => 'pending',
        'total_price' => 10,
    ]);
    $order->checkout_attempt_id = (string) \Illuminate\Support\Str::uuid();
    $order->reservation_expires_at = now()->addMinutes(30);
    $order->stripe_request_started_at = now();
    $order->save();

    $this->actingAs($user)
        ->from('/profile')
        ->delete('/profile', ['password' => 'password'])
        ->assertSessionHasErrorsIn('userDeletion', 'checkout')
        ->assertRedirect('/profile');

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseHas('users', ['id' => $user->id]);
    $this->assertDatabaseHas('orders', [
        'id' => $order->id,
        'payment_status' => 'pending',
    ]);
});

test('account deletion preserves order details while a paid order is still being fulfilled', function (string $status) {
    $user = User::factory()->create();

    $orderDetails = [
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'payment_status' => 'paid',
        'total_price' => 10,
    ];

    $deliveredOrder = $user->orders()->create($orderDetails + [
        'status' => 'delivered',
    ]);

    $activeOrder = $user->orders()->create($orderDetails + [
        'status' => $status,
    ]);

    $this->actingAs($user)
        ->from('/profile')
        ->delete('/profile', ['password' => 'password'])
        ->assertSessionHasErrorsIn('userDeletion', 'checkout')
        ->assertRedirect('/profile');

    $this->assertAuthenticatedAs($user);
    $this->assertDatabaseHas('users', ['id' => $user->id]);

    $this->assertDatabaseHas('orders', $orderDetails + [
        'id' => $deliveredOrder->id,
        'user_id' => $user->id,
        'status' => 'delivered',
    ]);

    $this->assertDatabaseHas('orders', $orderDetails + [
        'id' => $activeOrder->id,
        'user_id' => $user->id,
        'status' => $status,
    ]);
    $this->get('/profile')
        ->assertOk()
        ->assertSeeText('A paid order is still being fulfilled.');
})->with(['pending', 'in progress']);
