<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * Database-enforced idempotency for every marketplace stock operation.
 *
 * The ledger table itself has no uniqueness constraint on business operations,
 * so this table is the guard: an `operation_key` can only be claimed once, which
 * makes double-clicks, queue replays and concurrent workers safe by construction.
 */
#[Fillable([
    'operation_key',
    'supply_order_id',
    'supply_order_line_id',
    'entity_type',
    'entity_id',
    'action',
    'quantity',
    'movement_id',
])]
class SupplyInventoryOperation extends Model
{
    protected $table = 'sp_supply_inventory_operations';

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    public static function key(string ...$parts): string
    {
        return substr(hash('sha256', implode('|', $parts)), 0, 64);
    }
}
