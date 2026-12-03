<?php

namespace App\Models\Marketplace;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'supply_order_id',
    'buyer_organization_id',
    'seller_organization_id',
    'rating',
    'communication_rating',
    'accuracy_rating',
    'packaging_rating',
    'comment',
    'state',
    'created_by',
])]
class SupplierReview extends Model
{
    protected $table = 'sp_supplier_reviews';

    public const MIN_RATING = 1;

    public const MAX_RATING = 5;

    protected function casts(): array
    {
        return [
            'rating' => 'int',
            'communication_rating' => 'int',
            'accuracy_rating' => 'int',
            'packaging_rating' => 'int',
        ];
    }
}
