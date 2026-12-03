<?php

namespace App\Models\Marketplace;

use App\Marketplace\States;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A published supply listing.
 *
 * `source_type`/`source_id` point at the seller's own Product or Item. That pair
 * is private: buyers only ever receive the offer's public UUID, title, snapshot
 * image and commercial terms.
 */
#[Fillable([
    'public_id',
    'seller_organization_id',
    'source_type',
    'source_id',
    'title',
    'description',
    'image_url',
    'image_asset_path',
    'image_state',
    'image_updated_at',
    'unit',
    'currency',
    'unit_price',
    'min_order_qty',
    'order_multiple',
    'max_order_qty',
    'lead_time_days',
    'shipping_charge',
    'shipping_note',
    'service_regions',
    'availability_visibility',
    'availability_cap',
    'state',
    'published_at',
    'expires_at',
    'created_by',
])]
class SupplyOffer extends Model
{
    protected $table = 'sp_supply_offers';

    protected $attributes = [
        'state' => States::OFFER_DRAFT,
        'image_state' => States::IMAGE_NONE,
    ];

    protected function casts(): array
    {
        return [
            'service_regions' => 'array',
            'unit_price' => 'float',
            'min_order_qty' => 'float',
            'order_multiple' => 'float',
            'max_order_qty' => 'float',
            'shipping_charge' => 'float',
            'availability_cap' => 'float',
            'lead_time_days' => 'int',
            'published_at' => 'datetime',
            'expires_at' => 'datetime',
            'image_updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $offer) {
            $offer->public_id ??= (string) Str::uuid();
        });
    }

    public static function findPublic(string $publicId): ?self
    {
        return static::where('public_id', $publicId)->first();
    }

    public function isPublished(): bool
    {
        if ($this->state !== States::OFFER_PUBLISHED) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    /** Round a requested quantity up to the seller's order multiple. */
    public function roundToMultiple(float $quantity): float
    {
        $multiple = $this->order_multiple > 0 ? $this->order_multiple : 1.0;

        return ceil($quantity / $multiple) * $multiple;
    }

    public function clampToLimits(float $quantity): float
    {
        $quantity = max($quantity, (float) $this->min_order_qty);

        if ($this->max_order_qty !== null) {
            $quantity = min($quantity, (float) $this->max_order_qty);
        }

        return $quantity;
    }
}
