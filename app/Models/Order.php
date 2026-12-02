<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Builder;

class Order extends Model
{
    use HasFactory;

     protected $fillable = [
        'receiver_name',
        'receiver_address',
        'receiver_phone',
        'user_id',
        'product_id',
        'quantity',
        'unit_price',
        'total_price',
        'payment_status',
        'status',
        'stripe_payment_id',
        'invoice_number',
    ];
    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'product_id' => 'integer',
            'quantity' => 'integer',
            'unit_price' => 'decimal:2',
            'total_price' => 'decimal:2',
            'checkout_cart_snapshot' => 'array',
        ];
    }

        public function scopeForFulfillment(Builder $query): Builder
    {
        return $query->where(function (Builder $orders) {
            $orders->whereNull('checkout_attempt_id')
                ->orWhere('payment_status', 'paid');
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }
    public function lineItems(): array
    {
        if ($this->items->isEmpty()) {
            return [[
                'title' => $this->product?->product_title ?? 'Product unavailable',
                'quantity' => $this->quantity,
                'unit_price' => $this->unit_price,
                'total_price' => $this->total_price,
            ]];
        }

        return $this->items->map(fn (OrderItem $item) => [
            'title' => $item->product_title,
            'quantity' => $item->quantity,
            'unit_price' => $item->unit_price,
            'total_price' => $item->total_price,
        ])->all();
    }

}
