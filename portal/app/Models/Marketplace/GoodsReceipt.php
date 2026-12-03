<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable([
    'public_id',
    'supply_order_id',
    'shipment_id',
    'buyer_organization_id',
    'reference',
    'note',
    'received_by',
    'received_at',
])]
class GoodsReceipt extends Model
{
    protected $table = 'sp_goods_receipts';

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $receipt) {
            $receipt->public_id ??= (string) Str::uuid();
        });
    }

    public function lines()
    {
        return $this->hasMany(GoodsReceiptLine::class);
    }
}
