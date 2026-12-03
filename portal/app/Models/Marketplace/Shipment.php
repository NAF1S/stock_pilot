<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

#[Fillable([
    'public_id',
    'supply_order_id',
    'seller_organization_id',
    'reference',
    'carrier',
    'tracking_number',
    'shipped_on',
    'promised_on',
    'created_by',
])]
class Shipment extends Model
{
    protected $table = 'sp_shipments';

    protected function casts(): array
    {
        return [
            'shipped_on' => 'date',
            'promised_on' => 'date',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $shipment) {
            $shipment->public_id ??= (string) Str::uuid();
        });
    }

    public function lines()
    {
        return $this->hasMany(ShipmentLine::class);
    }

    public function order()
    {
        return $this->belongsTo(SupplyOrder::class, 'supply_order_id');
    }
}
