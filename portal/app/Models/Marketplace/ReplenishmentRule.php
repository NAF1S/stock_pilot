<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'organization_id',
    'entity_type',
    'entity_id',
    'mode',
    'supplier_ids',
    'allow_fallback_supplier',
    'cover_days',
    'review_period_days',
    'service_level',
    'max_lead_time_days',
    'max_unit_price',
    'max_order_qty',
    'max_order_budget',
    'max_rolling_spend',
    'rolling_spend_days',
    'min_hours_between_requests',
    'forecast_max_age_hours',
    'require_fresh_forecast',
    'paused',
    'last_run_at',
    'created_by',
])]
class ReplenishmentRule extends Model
{
    protected $table = 'sp_replenishment_rules';

    /**
     * Default to `suggest`, never `auto`: a rule created without an explicit mode
     * must not start sending purchase requests.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'mode' => \App\Marketplace\States::RULE_SUGGEST,
        'paused' => false,
        'allow_fallback_supplier' => false,
        'require_fresh_forecast' => true,
    ];

    protected function casts(): array
    {
        return [
            'supplier_ids' => 'array',
            'allow_fallback_supplier' => 'boolean',
            'service_level' => 'float',
            'max_unit_price' => 'float',
            'max_order_qty' => 'float',
            'max_order_budget' => 'float',
            'max_rolling_spend' => 'float',
            'require_fresh_forecast' => 'boolean',
            'paused' => 'boolean',
            'last_run_at' => 'datetime',
        ];
    }

    /** Only an unpaused auto rule may send a request without a human. */
    public function canAutoSend(): bool
    {
        return $this->mode === \App\Marketplace\States::RULE_AUTO && ! $this->paused;
    }
}
