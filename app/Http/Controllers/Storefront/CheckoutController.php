<?php

namespace App\Http\Controllers\Storefront;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\ProductCart;
use App\Models\Product;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use App\Http\Requests\Storefront\CheckoutPaymentRequest;
use App\Services\CheckoutSettlementService;

class CheckoutController extends Controller
{
    public function __construct(
        private readonly CheckoutSettlementService $settlementService
    ) {
    }

    public function show(Request $request)
    {
        $userId = (int) Auth::id();
        $checkoutAttemptId = $request->session()->get('checkout_attempt_id');

        $existingOrder = $checkoutAttemptId === null
            ? null
            : Order::where('user_id', $userId)
                ->where('checkout_attempt_id', $checkoutAttemptId)
                ->first();

        if ($existingOrder?->payment_status === 'pending') {
            return redirect()->route('cartproduct')
                ->with('cart_message', 'Your payment is being verified.');
        }

        $cart = ProductCart::where('user_id', $userId)->with('product')->get();

        if ($cart->isEmpty()) {
            return redirect()->route('cartproduct')
                ->with('cart_message', 'Your cart is empty.');
        }

        $total = 0;

        foreach ($cart as $cartProduct) {
            if (!$cartProduct->product) {
                return redirect()->route('cartproduct')
                    ->with('cart_message', 'Some products in your cart are no longer available.');
            }

            $quantity = $cartProduct->quantity ?? 1;

            if ($cartProduct->product->product_quantity < $quantity) {
                return redirect()->route('cartproduct')
                    ->with('cart_message', $cartProduct->product->product_title . ' does not have enough stock.');
            }

            $total += $cartProduct->product->product_prices * $quantity;
        }

        if ($checkoutAttemptId === null || $existingOrder !== null) {
            $checkoutAttemptId = (string) Str::uuid();
            $request->session()->put('checkout_attempt_id', $checkoutAttemptId);
        }

        return view('stripe', compact('cart', 'total', 'checkoutAttemptId'));
    }

    public function store(CheckoutPaymentRequest $request)
    {
        $userId = (int) Auth::id();
        $attemptId = strtolower($request->validated('checkout_attempt_id') ?? (string) Str::uuid());

        $order = $this->reserveCheckout($request, $userId, $attemptId);

        $now = now();
        $shouldSendCharge = $order->wasRecentlyCreated
            && Order::whereKey($order->id)
                ->where('payment_status', 'pending')
                ->whereNull('stripe_request_started_at')
                ->where('reservation_expires_at', '>', $now)
                ->update(['stripe_request_started_at' => $now]) === 1;

        if ($shouldSendCharge) {
            try {
                \Stripe\Stripe::setApiKey(config('services.stripe.secret'));

                $charge = \Stripe\Charge::create([
                    'amount' => (int) round((float) $order->total_price * 100),
                    'currency' => 'usd',
                    'source' => $request->validated('stripeToken'),
                    'description' => 'Payment for ' . $order->invoice_number,
                    'metadata' => [
                        'checkout_attempt_id' => $attemptId,
                        'invoice_number' => $order->invoice_number,
                        'user_id' => (string) $userId,
                    ],
                ], [
                    'idempotency_key' => 'checkout:' . $attemptId,
                ]);

                if ($charge->paid === true) {
                    $order = $this->settlementService->settle($order, $charge->id);
                }
            } catch (\Stripe\Exception\CardException) {
                $order = $this->settlementService->settle($order, null);
            } catch (\Throwable $exception) {
                report($exception);
            }
        }

        return match ($order->payment_status) {
            'paid' => redirect()->route('payment.success', [
                'invoiceNumber' => $order->invoice_number,
            ]),
            'failed' => redirect()->route('checkout')
                ->with('error', 'Your card was declined. Please start a new checkout.'),
            'expired' => redirect()->route('checkout')
                ->with('error', 'Your checkout expired. Please start a new checkout.'),
            default => redirect()->route('cartproduct')
                ->with('cart_message', 'Your payment is being verified.'),
        };
    }

    private function reserveCheckout(CheckoutPaymentRequest $request, int $userId, string $attemptId): Order
    {
        return DB::transaction(function () use ($request, $userId, $attemptId) {
            User::whereKey($userId)->lockForUpdate()->firstOrFail();

            $existingOrder = Order::where('checkout_attempt_id', $attemptId)->first();

            if ($existingOrder !== null) {
                abort_unless($existingOrder->user_id === $userId, 404);

                return $existingOrder;
            }

            $cart = ProductCart::where('user_id', $userId)
                ->orderBy('product_id')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

           if ($cart->isEmpty()) {
            abort(redirect()->route('cartproduct')
                ->with('cart_message', 'Your cart is empty.'));
        }

            $order = new Order();
            $order->checkout_attempt_id = $attemptId;
            $order->receiver_name = $request->validated('receiver_name');
            $order->receiver_address = $request->validated('receiver_address');
            $order->receiver_phone = $request->validated('receiver_phone');
            $order->user_id = $userId;
            $order->total_price = 0;
            $order->payment_status = 'pending';
            $order->status = 'pending';
            $order->invoice_number = $this->generateInvoiceNumber();
            $order->reservation_expires_at = now()->addMinutes(30);
            $order->save();

            $total = 0;

            foreach ($cart->groupBy('product_id') as $productId => $cartRows) {
                $product = Product::whereKey($productId)->lockForUpdate()->first();
                $quantity = $cartRows->sum(fn (ProductCart $row) => $row->quantity ?? 1);

               if ($product === null) {
                    abort(redirect()->route('cartproduct')
                        ->with('cart_message', 'Some products are no longer available.'));
                }

                if ($product->product_quantity < $quantity) {
                    abort(redirect()->route('cartproduct')
                        ->with('cart_message', $product->product_title . ' does not have enough stock.'));
                }

                $item = new OrderItem();
                $item->product_id = $product->id;
                $item->product_title = $product->product_title;
                $item->quantity = $quantity;
                $item->unit_price = $product->product_prices;
                $item->total_price = $item->unit_price * $quantity;
                $order->items()->save($item);

                $product->decrement('product_quantity', $quantity);
                $total += $item->total_price;
            }

            $order->total_price = $total;
            $order->checkout_cart_snapshot = $cart->map(fn (ProductCart $row) => [
                'cart_item_id' => $row->id,
                'quantity' => $row->quantity ?? 1,
            ])->values()->all();

            $order->save();

            return $order;
        }, 3);
    }

    public function success(string $invoiceNumber)
    {
        $orders = Order::where(
            'invoice_number',
            $invoiceNumber
        )
            ->where('user_id', Auth::id())
            ->where('payment_status', 'paid')
            ->with(['product', 'user', 'items'])
            ->orderBy('id')
            ->get();

        abort_if($orders->isEmpty(), 404);

        $firstOrder = $orders->first();

        $total = $orders->sum(function ($order) {
            return (float) $order->total_price;
        });

        $lineItems = $orders->flatMap(fn (Order $order) => $order->lineItems());
        return view('payment-success', compact(
            'orders',
            'lineItems',
            'firstOrder',
            'invoiceNumber',
            'total'
        ));
    }

    private function generateInvoiceNumber(): string
    {
        do {
            $invoiceNumber = 'INV-' .
                now()->format('Ymd') .
                '-' .
                strtoupper(Str::random(6));
        } while (
            Order::where(
                'invoice_number',
                $invoiceNumber
            )->exists()
        );

    return $invoiceNumber;
    }
}
