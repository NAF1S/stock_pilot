<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'supply_order_id',
    'offer_id',
    'title_snapshot',
    'image_snapshot',
    'unit_snapshot',
    'source_type',
    'requested_qty',
    'countered_qty',
    'accepted_qty',
    'shipped_qty',
    'received_qty',
    'rejected_qty',
    'unit_price',
    'line_total',
    'sort',
])]
class SupplyOrderLine extends Model
{
    protected $table = 'sp_supply_order_lines';

    protected function casts(): array
    {
        return [
            'requested_qty' => 'float',
            'countered_qty' => 'float',
            'accepted_qty' => 'float',
            'shipped_qty' => 'float',
            'received_qty' => 'float',
            'rejected_qty' => 'float',
            'unit_price' => 'float',
            'line_total' => 'float',
        ];
    }

    public function order()
    {
        return $this->belongsTo(SupplyOrder::class, 'supply_order_id');
    }

    public function offer()
    {
        return $this->belongsTo(SupplyOffer::class, 'offer_id');
    }

    public function components()
    {
        return $this->hasMany(SupplyOrderComponent::class);
    }

    /** Accepted minus already shipped — what the seller may still dispatch. */
    public function remainingToShip(): float
    {
        return max(0.0, round(($this->accepted_qty ?? 0) - $this->shipped_qty, 4));
    }

    /** Shipped minus already received minus rejected — what the buyer may still take in. */
    public function remainingToReceive(): float
    {
        return max(0.0, round($this->shipped_qty - $this->received_qty - $this->rejected_qty, 4));
    }
}
