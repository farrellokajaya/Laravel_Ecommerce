<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function () {
            DB::table('orders')
                ->select('id', 'user_id', 'invoice_number')
                ->whereNotNull('product_id')
                ->chunkById(200, function ($candidates) {
                    foreach ($candidates as $candidate) {
                        $this->backfillOrder($candidate);
                    }
                });
        });
    }

    private function backfillOrder(object $candidate): void
    {
        $query = DB::table('orders');

        if (trim((string) $candidate->invoice_number) === '') {
            $query->where('id', $candidate->id);
        } else {
            $query->where('user_id', $candidate->user_id)
                ->where('invoice_number', $candidate->invoice_number);
        }

        $orders = $query->orderBy('id')->lockForUpdate()->get();

        // An earlier candidate in the same chunk may have processed this invoice.
        $stillLegacy = $orders->contains(
            fn ($order) => $order->id === $candidate->id && $order->product_id !== null
        );

        if (!$stillLegacy) {
            return;
        }

        $primary = $orders->first();
        $orderIds = $orders->pluck('id')->all();

        if (DB::table('order_items')->whereIn('order_id', $orderIds)->exists()) {
            throw new RuntimeException("Order group {$primary->id} already has line items.");
        }

        $sharedFields = [
            'invoice_number',
            'stripe_payment_id',
            'payment_status',
            'status',
            'receiver_name',
            'receiver_address',
            'receiver_phone',
        ];

        foreach ($orders as $order) {
            if ($order->product_id === null) {
                throw new RuntimeException("Order {$order->id} has no legacy product.");
            }

            foreach ($sharedFields as $field) {
                if ($order->{$field} !== $primary->{$field}) {
                    throw new RuntimeException(
                        "Order {$order->id} has a conflicting {$field} in order group {$primary->id}."
                    );
                }
            }
        }

        $productTitles = DB::table('products')
            ->whereIn('id', $orders->pluck('product_id')->unique()->all())
            ->pluck('product_title', 'id');

        foreach ($orders as $order) {
            DB::table('order_items')->insert([
                'order_id' => $primary->id,
                'product_id' => $order->product_id,
                'product_title' => $productTitles[$order->product_id] ?? 'Product unavailable',
                'quantity' => $order->quantity,
                'unit_price' => $order->unit_price,
                'total_price' => $order->total_price,
                'created_at' => $order->created_at,
                'updated_at' => $order->updated_at,
            ]);
        }

        $total = DB::table('orders')->whereIn('id', $orderIds)->sum('total_price');

        DB::table('orders')->where('id', $primary->id)->update([
            'product_id' => null,
            'quantity' => 1,
            'unit_price' => 0,
            'total_price' => $total,
        ]);

        DB::table('orders')->whereIn('id', $orderIds)
            ->where('id', '<>', $primary->id)
            ->delete();
    }

    public function down(): void
    {
        throw new RuntimeException(
            'The legacy order backfill cannot restore the original order rows.'
        );
    }
};
