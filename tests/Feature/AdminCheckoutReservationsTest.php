<?php

use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Str;

it('keeps unpaid checkout reservations out of admin fulfillment', function () {
    $buyer = User::factory()->create();
    $admin = User::factory()->create(['user_type' => 'admin']);

    $attributes = [
        'user_id' => $buyer->id,
        'receiver_name' => 'Test Buyer',
        'receiver_address' => '123 Test Street',
        'receiver_phone' => '081234567890',
        'total_price' => 10,
        'status' => 'pending',
    ];

    $legacyOrder = Order::create($attributes + ['payment_status' => 'COD']);

    $this->actingAs($admin);

    foreach (['pending', 'failed', 'expired'] as $paymentStatus) {
        $reservation = new Order($attributes + ['payment_status' => $paymentStatus]);
        $reservation->checkout_attempt_id = (string) Str::uuid();
        $reservation->save();

        $this->post(route('admin.change_status', ['id' => $reservation->id]), [
            'status' => 'delivered',
        ])->assertNotFound();

        $this->get(route('admin.downloadpdf', ['id' => $reservation->id]))
            ->assertNotFound();

        expect($reservation->fresh()->status)->toBe('pending');
    }

    $this->get(route('admin.vieworder'))
        ->assertOk()
        ->assertViewHas('orders', fn ($orders) =>
            $orders->pluck('id')->all() === [$legacyOrder->id]
        );

    $this->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('orderCount', 1)
        ->assertViewHas('pendingOrderCount', 1)
        ->assertViewHas('recentOrders', fn ($orders) =>
            $orders->pluck('id')->all() === [$legacyOrder->id]
        );
});