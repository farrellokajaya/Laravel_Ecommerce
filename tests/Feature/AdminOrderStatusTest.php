<?php

use App\Models\Order;
use App\Models\User;

beforeEach(function () {
    $this->buyer = User::factory()->create();

    $this->order = Order::create([
        'user_id' => $this->buyer->id,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'total_price' => 10,
        'payment_status' => 'paid',
        'status' => 'pending',
    ]);

    $this->updateUrl = route('admin.change_status', ['id' => $this->order->id]);
});

it('lets an admin update an eligible order status', function (string $initialStatus, string $newStatus) {
    $admin = User::factory()->create(['user_type' => 'admin']);
    $ordersPage = route('admin.vieworder');
    $this->order->update(['status' => $initialStatus]);

    $this->actingAs($admin)
        ->from($ordersPage)
        ->post($this->updateUrl, ['status' => $newStatus])
        ->assertRedirect($ordersPage)
        ->assertSessionHas('status_message', 'Order status updated successfully!');

    expect($this->order->fresh()->status)->toBe($newStatus);
})->with([
    'pending' => ['in progress', 'pending'],
    'in progress' => ['pending', 'in progress'],
    'delivered' => ['pending', 'delivered'],
    'canceled' => ['pending', 'canceled'],
]);

it('rejects missing or invalid status input', function (array $payload) {
    $admin = User::factory()->create(['user_type' => 'admin']);
    $ordersPage = route('admin.vieworder');

    $this->actingAs($admin)
        ->from($ordersPage)
        ->post($this->updateUrl, $payload)
        ->assertRedirect($ordersPage)
        ->assertSessionHasErrors('status');

    expect($this->order->fresh()->status)->toBe('pending');
})->with([
    'missing status' => [[]],
    'invalid status' => [['status' => 'shipped']],
]);

it('forbids a buyer from updating their own order status', function () {
    $this->actingAs($this->buyer)
        ->post($this->updateUrl, ['status' => 'delivered'])
        ->assertForbidden();

    expect($this->order->fresh()->status)->toBe('pending');
});
