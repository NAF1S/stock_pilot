<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A buyer's explicit confirmation that one offer maps to one of their own
 * inventory records (and the unit conversion between them).
 *
 * Required before receiving, and required before automation may buy: fuzzy
 * name/SKU matching is never enough to authorize a purchase.
 */
#[Fillable([
    'buyer_organization_id',
    'offer_id',
    'target_type',
    'target_id',
    'conversion_ratio',
    'confirmed_by',
    'confirmed_at',
])]
class SupplyMapping extends Model
{
    protected $table = 'sp_supply_mappings';

    protected function casts(): array
    {
        return [
            'conversion_ratio' => 'float',
            'confirmed_at' => 'datetime',
        ];
    }
}
