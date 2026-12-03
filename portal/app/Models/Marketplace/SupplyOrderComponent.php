<?php

namespace App\Models\Marketplace;

use App\Marketplace\States;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'supply_order_id',
    'supply_order_line_id',
    'entity_type',
    'entity_id',
    'quantity_per_seller_unit',
    'accepted_qty',
    'reserved_qty',
    'confirmed_qty',
    'released_qty',
    'state',
])]
class SupplyOrderComponent extends Model
{
    protected $table = 'sp_supply_order_components';

    protected $attributes = ['state' => States::ORDER_REQUESTED];

    protected function casts(): array
    {
        return [
            'quantity_per_seller_unit' => 'float',
            'accepted_qty' => 'float',
            'reserved_qty' => 'float',
            'confirmed_qty' => 'float',
            'released_qty' => 'float',
        ];
    }

    public function line()
    {
        return $this->belongsTo(SupplyOrderLine::class, 'supply_order_line_id');
    }

    /** Still held against the order (not yet shipped or released). */
    public function outstandingReserved(): float
    {
        return max(0.0, round($this->reserved_qty - $this->confirmed_qty - $this->released_qty, 4));
    }
}
