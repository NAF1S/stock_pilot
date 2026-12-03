<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'sourcing_need_id',
    'offer_id',
    'quantity',
    'unit_price',
    'shipping',
    'landed_total',
    'expected_arrival_on',
    'arrives_in_time',
    'eligible',
    'rejection_reasons',
    'score',
    'rank',
    'score_components',
    'input_snapshot',
])]
class SourcingOption extends Model
{
    protected $table = 'sp_sourcing_options';

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'unit_price' => 'float',
            'shipping' => 'float',
            'landed_total' => 'float',
            'expected_arrival_on' => 'date',
            'arrives_in_time' => 'boolean',
            'eligible' => 'boolean',
            'rejection_reasons' => 'array',
            'score' => 'float',
            'score_components' => 'array',
            'input_snapshot' => 'array',
        ];
    }

    public function need()
    {
        return $this->belongsTo(SourcingNeed::class, 'sourcing_need_id');
    }

    public function offer()
    {
        return $this->belongsTo(SupplyOffer::class, 'offer_id');
    }
}
