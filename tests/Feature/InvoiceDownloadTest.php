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

it('keeps retained admin invoices separate and preserves dashboard revenue', function () {
    $admin = User::factory()->create(['user_type' => 'admin']);
    $sales = [];

    foreach (['Book' => 10.0, 'Notebook' => 25.0] as $title => $total) {
        $buyer = User::factory()->create();
        $product = Product::create([
            'product_title' => $title,
            'product_prices' => $total,
            'product_quantity' => 5,
        ]);

        $order = $buyer->orders()->create([
            'receiver_name' => 'Test Buyer',
            'receiver_address' => '123 Test Street',
            'receiver_phone' => '081234567890',
            'invoice_number' => 'INV-LEGACY-SHARED',
            'payment_status' => 'paid',
            'status' => 'delivered',
            'total_price' => $total,
        ]);

        $order->items()->forceCreate([
            'product_id' => $product->id,
            'product_title' => $title,
            'quantity' => 1,
            'unit_price' => $total,
            'total_price' => $total,
        ]);

        $sales[] = compact('buyer', 'order', 'title', 'total');
    }

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('totalRevenue', 35.0);

    foreach ($sales as $sale) {
        $this->actingAs($sale['buyer'])
            ->delete('/profile', ['password' => 'password'])
            ->assertSessionHasNoErrors()
            ->assertRedirect('/');
    }

    $this->actingAs($admin)->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('totalRevenue', 35.0);

    $invoiceData = [];
    \Illuminate\Support\Facades\View::composer(
        'admin.invoice',
        function (\Illuminate\View\View $view) use (&$invoiceData) {
            $invoiceData = $view->getData();
        }
    );

    foreach ($sales as $sale) {
        $orderId = $sale['order']->id;

        $this->get(route('admin.downloadpdf', ['id' => $orderId]))
            ->assertOk()
            ->assertDownload(sprintf('giftos-invoice-%05d.pdf', $orderId));

        $this->post(route('admin.change_status', ['id' => $orderId]), [
            'status' => 'pending',
        ])->assertNotFound();

        $this->assertDatabaseHas('orders', [
            'id' => $orderId,
            'user_id' => null,
            'status' => 'delivered',
        ]);
        expect($invoiceData['total'])->toBe($sale['total']);
        expect($invoiceData['lineItems']->pluck('title')->all())->toBe([$sale['title']]);
    }
});
