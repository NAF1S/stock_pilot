<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['shipment_id', 'supply_order_line_id', 'quantity'])]
class ShipmentLine extends Model
{
    protected $table = 'sp_shipment_lines';

    protected function casts(): array
    {
        return ['quantity' => 'float'];
    }

    public function shipment()
    {
        return $this->belongsTo(Shipment::class);
    }
}
