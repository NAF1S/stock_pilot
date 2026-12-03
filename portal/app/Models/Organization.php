<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'name',
    'status',
    'status_reason',
    'status_changed_at',
    'approved_at',
    'cancelled_at',
    'currency',
    'timezone',
    'low_stock_email',
    'whatsapp_number',
    'whatsapp_visibility',
    'whatsapp_verified_at',
    'is_qa',
    'settings',
])]
class Organization extends \Illuminate\Database\Eloquent\Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ON_HOLD = 'on_hold';

    public const STATUS_CANCELLED = 'cancelled';

    public const STATUSES = [
        self::STATUS_PENDING,
        self::STATUS_ACTIVE,
        self::STATUS_ON_HOLD,
        self::STATUS_CANCELLED,
    ];

    protected $table = 'sp_organizations';

    /**
     * Default new organizations to active.
     *
     * The database default is `pending` (the safe floor for a raw insert), but
     * the only path allowed to create an unapproved organization is public
     * self-registration, which passes `pending` explicitly. Everything else —
     * the first-run installer, seeders, factories and tests — has always meant
     * "an existing, working workspace", which is the same rule the status
     * migration's backfill applies.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => self::STATUS_ACTIVE,
        'whatsapp_visibility' => 'on_request',
        'is_qa' => false,
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'status_changed_at' => 'datetime',
            'approved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'whatsapp_verified_at' => 'datetime',
            'is_qa' => 'boolean',
        ];
    }

    public function users(): HasMany
    {
        return $this->hasMany(User::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(Item::class);
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    public function stores(): HasMany
    {
        return $this->hasMany(StoreConnection::class);
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    /** Test/QA tenants are excluded from discovery, ranking and business metrics. */
    public function isQa(): bool
    {
        return (bool) $this->is_qa;
    }

    /**
     * The WhatsApp number as a normalized value object, or null when unset or
     * malformed. Read paths never throw on a legacy value.
     */
    public function whatsApp(): ?\App\Marketplace\WhatsAppNumber
    {
        return \App\Marketplace\WhatsAppNumber::stored($this->whatsapp_number);
    }

    /** Whether other tenants may see/use this organization's WhatsApp contact. */
    public function sharesWhatsAppPublicly(): bool
    {
        return $this->whatsapp_visibility === \App\Marketplace\States::WHATSAPP_PUBLIC
            && $this->whatsApp() !== null;
    }

    /**
     * The single source of truth for whether this tenant may use the product.
     * Only an approved (active) organization gets through any access gate.
     */
    public function isUsable(): bool
    {
        return $this->isActive();
    }
}
