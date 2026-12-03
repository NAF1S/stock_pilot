<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'supply_order_id',
    'offer_id',
    'acting_organization_id',
    'counterparty_organization_id',
    'actor_user_id',
    'actor_kind',
    'action',
    'state_from',
    'state_to',
    'idempotency_key',
    'before',
    'after',
    'occurred_at',
])]
class SupplyEvent extends Model
{
    protected $table = 'sp_supply_events';

    public $timestamps = false;

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'occurred_at' => 'datetime',
        ];
    }
}
