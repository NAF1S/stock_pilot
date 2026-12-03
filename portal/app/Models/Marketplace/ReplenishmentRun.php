<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'trigger_key',
    'rule_id',
    'sourcing_need_id',
    'outcome',
    'reason_codes',
    'input_snapshot',
    'supply_order_public_id',
    'actor',
])]
class ReplenishmentRun extends Model
{
    protected $table = 'sp_replenishment_runs';

    protected function casts(): array
    {
        return [
            'reason_codes' => 'array',
            'input_snapshot' => 'array',
        ];
    }
}
