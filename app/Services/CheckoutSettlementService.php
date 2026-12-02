<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Product;
use App\Models\ProductCart;
use Illuminate\Support\Facades\DB;

class CheckoutSettlementService
{
    public function settle(Order $order, ?string $chargeId): Order
    {
        return DB::transaction(function () use ($order, $chargeId) {
            $order = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($order->payment_status !== 'pending') {
                return $order;
            }

            if ($chargeId === null) {
                $this->restoreReservedStock($order);
                $order->payment_status = 'failed';
            } else {
                foreach ($order->checkout_cart_snapshot ?? [] as $reservedRow) {
                    $currentRow = ProductCart::whereKey($reservedRow['cart_item_id'])
                        ->where('user_id', $order->user_id)
                        ->lockForUpdate()
                        ->first();

                    if ($currentRow === null) {
                        continue;
                    }

                    $remaining = $currentRow->quantity - $reservedRow['quantity'];

                    if ($remaining > 0) {
                        $currentRow->update(['quantity' => $remaining]);
                    } else {
                        $currentRow->delete();
                    }
                }

                $order->payment_status = 'paid';
                $order->stripe_payment_id = $chargeId;
            }

            $order->reservation_expires_at = null;
            $order->save();

            return $order;
        }, 3);
    }

    public function expireUnsentReservations(): int
    {
        $candidates = Order::query()
            ->whereNotNull('checkout_attempt_id')
            ->where('payment_status', 'pending')
            ->whereNull('stripe_request_started_at')
            ->where('reservation_expires_at', '<=', now());

        $releasedCount = 0;

        foreach ((clone $candidates)->select('id')->lazyById(100) as $candidate) {
            $released = DB::transaction(function () use ($candidates, $candidate) {
                $order = (clone $candidates)
                    ->whereKey($candidate->id)
                    ->lockForUpdate()
                    ->first();

                if ($order === null) {
                    return false;
                }

                $this->restoreReservedStock($order);

                $order->payment_status = 'expired';
                $order->reservation_expires_at = null;
                $order->save();

                return true;
            }, 3);

            if ($released) {
                $releasedCount++;
            }
        }

        return $releasedCount;
    }

    private function restoreReservedStock(Order $order): void
    {
        foreach ($order->items()->orderBy('product_id')->get() as $item) {
            Product::whereKey($item->product_id)
                ->increment('product_quantity', $item->quantity);
        }
    }
}