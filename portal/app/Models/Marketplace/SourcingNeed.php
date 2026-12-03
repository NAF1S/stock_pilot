<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable([
    'public_id',
    'organization_id',
    'entity_type',
    'entity_id',
    'effective_available',
    'daily_demand',
    'horizon_demand',
    'safety_buffer',
    'inbound_qty',
    'required_qty',
    'projected_stockout_on',
    'order_by_date',
    'risk_level',
    'currency',
    'budget_cap',
    'lead_time_days',
    'review_period_days',
    'cover_days',
    'service_level',
    'forecast_model',
    'forecast_generated_at',
    'confidence',
    'inputs',
    'algorithm_version',
    'computed_at',
    'expires_at',
])]
class SourcingNeed extends Model
{
    protected $table = 'sp_sourcing_needs';

    protected function casts(): array
    {
        return [
            'effective_available' => 'float',
            'daily_demand' => 'float',
            'horizon_demand' => 'float',
            'safety_buffer' => 'float',
            'inbound_qty' => 'float',
            'required_qty' => 'float',
            'budget_cap' => 'float',
            'service_level' => 'float',
            'projected_stockout_on' => 'date',
            'order_by_date' => 'date',
            'forecast_generated_at' => 'datetime',
            'computed_at' => 'datetime',
            'expires_at' => 'datetime',
            'inputs' => 'array',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $need) {
            $need->public_id ??= (string) Str::uuid();
        });
    }

    public function options()
    {
        return $this->hasMany(SourcingOption::class)->orderBy('rank');
    }
}
