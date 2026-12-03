<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'event_type',
    'aggregate_type',
    'aggregate_id',
    'dedupe_key',
    'payload',
    'attempts',
    'available_at',
    'delivered_at',
    'failed_at',
    'last_error',
])]
class SupplyOutboxMessage extends Model
{
    protected $table = 'sp_supply_outbox';

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'available_at' => 'datetime',
            'delivered_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }
}
