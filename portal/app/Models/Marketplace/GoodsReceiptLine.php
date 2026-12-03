<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'goods_receipt_id',
    'supply_order_line_id',
    'target_type',
    'target_id',
    'quantity',
    'rejected_quantity',
    'unit_cost',
    'discrepancy_reason',
    'movement_id',
])]
class GoodsReceiptLine extends Model
{
    protected $table = 'sp_goods_receipt_lines';

    protected function casts(): array
    {
        return [
            'quantity' => 'float',
            'rejected_quantity' => 'float',
            'unit_cost' => 'float',
        ];
    }
}
