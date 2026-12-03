<?php

namespace App\Models\Marketplace;

use App\Marketplace\States;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A seller's public catalog/identity card.
 *
 * Deliberately does NOT use BelongsToOrganization: the marketplace layer queries
 * by explicit party predicates. The tenant trait's single-organization scope
 * would hide every other seller's profile from a buyer.
 */
#[Fillable([
    'organization_id',
    'display_name',
    'tagline',
    'about',
    'logo_url',
    'logo_asset_path',
    'service_regions',
    'fulfillment_policy',
    'state',
    'whatsapp_public_override',
])]
class SupplierProfile extends Model
{
    protected $table = 'sp_supplier_profiles';

    protected $attributes = ['state' => States::PROFILE_DRAFT];

    protected function casts(): array
    {
        return [
            'service_regions' => 'array',
            'whatsapp_public_override' => 'boolean',
            'rating_average' => 'float',
            'on_time_rate' => 'float',
            'fill_rate' => 'float',
            'metrics_refreshed_at' => 'datetime',
        ];
    }

    public static function newForOrganization(int $organizationId): self
    {
        return new self(['organization_id' => $organizationId]);
    }

    public static function publicId(): string
    {
        return (string) Str::uuid();
    }

    public function isPublished(): bool
    {
        return $this->state === States::PROFILE_PUBLISHED;
    }
}
