<?php

use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;
use Stripe\Stripe;

it('stores one paid order with three line items for one checkout', function () {
    $user = User::factory()->create();

    $cart = [
        ['title' => 'Book', 'price' => 10, 'quantity' => 2],
        ['title' => 'Pen',  'price' => 5,  'quantity' => 1],
        ['title' => 'Bag',  'price' => 30, 'quantity' => 1],
    ];

    foreach ($cart as $line) {
        $product = Product::create([
            'product_title' => $line['title'],
            'product_prices' => $line['price'],
            'product_quantity' => 5,
        ]);

        $user->cartItems()->create([
            'product_id' => $product->id,
            'quantity' => $line['quantity'],
        ]);
    }

    $previousClient = ApiRequestor::httpClient();
    $previousKey = Stripe::getApiKey();
    $stripeClient = Mockery::mock(ClientInterface::class);
    $stripeClient->shouldReceive('request')->once()->andReturn([
        '{"id":"ch_test_order_items","object":"charge","paid":true}',
        200,
        [],
    ]);

    config(['services.stripe.secret' => 'sk_test_placeholder']);
    ApiRequestor::setHttpClient($stripeClient);

    try {
        $response = $this->actingAs($user)->post(route('checkout.payment'), [
            'receiver_name' => 'Test Buyer',
            'receiver_address' => '123 Test Street',
            'receiver_phone' => '081234567890',
            'stripeToken' => 'tok_test',
        ]);
    } finally {
        ApiRequestor::setHttpClient($previousClient);
        Stripe::setApiKey($previousKey);
    }

    $this->assertDatabaseCount('orders', 1);

    $order = Order::sole();
    $response->assertSessionMissing('cart_message');
    $response->assertRedirect(route('payment.success', [
        'invoiceNumber' => $order->invoice_number,
    ]));

    expect($order->payment_status)->toBe('paid');
    expect((float) $order->total_price)->toBe(55.0);
    expect($order->items()->count())->toBe(3);

    foreach ($cart as $line) {
        $this->assertDatabaseHas('order_items', [
            'order_id' => $order->id,
            'product_title' => $line['title'],
            'unit_price' => $line['price'],
            'quantity' => $line['quantity'],
            'total_price' => $line['price'] * $line['quantity'],
        ]);
    }

    $this->get(route('payment.success', [
        'invoiceNumber' => $order->invoice_number,
    ]))
        ->assertOk()
        ->assertSeeText('Book')
        ->assertSeeText('Pen')
        ->assertSeeText('Bag')
        ->assertSeeText('$55.00');

    $bookId = $order->items()->where('product_title', 'Book')->sole()->product_id;
    Product::findOrFail($bookId)->update(['product_title' => 'Hardcover Journal']);

    $this->assertDatabaseHas('products', [
        'id' => $bookId,
        'product_title' => 'Hardcover Journal',
    ]);
    $invoiceViews = [];

    foreach (['invoices.user', 'admin.invoice'] as $viewName) {
        \Illuminate\Support\Facades\View::composer(
            $viewName,
            function (\Illuminate\View\View $view) use (&$invoiceViews, $viewName) {
                $invoiceViews[$viewName] = $view->getData();
            }
        );
    }

    $this->get(route('invoice.download', [
        'invoiceNumber' => $order->invoice_number,
    ]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload($order->invoice_number . '.pdf');
    $this->get(route('myorders'))
        ->assertOk()
        ->assertViewHas('orders', fn ($orders) => $orders->pluck('id')->all() === [$order->id])
        ->assertSeeText('Book')
        ->assertSeeText('Pen')
        ->assertSeeText('Bag')
        ->assertSeeText('$55.00');

    $admin = User::factory()->create(['user_type' => 'admin']);
    $adminFilename = 'giftos-invoice-' . str_pad($order->id, 5, '0', STR_PAD_LEFT) . '.pdf';

    $this->actingAs($admin)
        ->get(route('admin.downloadpdf', ['id' => $order->id]))
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertDownload($adminFilename);

    expect($invoiceViews)->toHaveKeys(['invoices.user', 'admin.invoice']);

    $customerInvoice = $invoiceViews['invoices.user'];
    $adminInvoice = $invoiceViews['admin.invoice'];

    expect($customerInvoice['invoiceNumber'])->toBe($order->invoice_number);
    expect($adminInvoice['data']->invoice_number)->toBe($order->invoice_number);

    foreach ([$customerInvoice, $adminInvoice] as $invoice) {
        expect($invoice['lineItems']->pluck('title')->sort()->values()->all())
            ->toBe(['Bag', 'Book', 'Pen']);

        expect((float) $invoice['total'])->toBe(55.0);
    }
    $this->actingAs($admin)
        ->get(route('admin.dashboard'))
        ->assertOk()
        ->assertViewHas('orderCount', 1)
        ->assertViewHas('pendingOrderCount', 1)
        ->assertViewHas('totalRevenue', 55.0)
        ->assertSeeText('Book')
        ->assertSeeText('Pen')
        ->assertSeeText('Bag');
    $this->actingAs($admin)
        ->get(route('admin.vieworder', ['search' => 'Book']))
        ->assertOk()
        ->assertViewHas('orders', fn ($orders) => $orders->total() === 1
            && $orders->items()[0]->id === $order->id)
        ->assertSeeText('Book')
        ->assertSeeText('Pen')
        ->assertSeeText('Bag');

    $productsUrl = route('admin.viewproduct');

    $this->actingAs($admin)
        ->from($productsUrl)
        ->delete(route('admin.deleteproduct', ['id' => $bookId]))
        ->assertRedirect($productsUrl)
        ->assertSessionHas(
            'deleteproduct_message',
            'Product cannot be deleted because it is linked to an existing order.'
        );

    $this->assertDatabaseHas('products', ['id' => $bookId]);
});