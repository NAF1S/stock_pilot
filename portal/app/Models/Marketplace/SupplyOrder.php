<?php

namespace App\Models\Marketplace;

use App\Marketplace\States;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * One document from request to receipt.
 *
 * Two organizations own this row. Reads always use an explicit
 * `(buyer_org = ? OR seller_org = ?)` predicate — see MarketplacePartyContext.
 *
 * `state`, `payment_state` and `receipt_state` are separate on purpose: money and
 * goods move on different clocks, and collapsing them produces a document that
 * claims something untrue.
 */
#[Fillable([
    'public_id',
    'reference',
    'buyer_organization_id',
    'seller_organization_id',
    'origin',
    'state',
    'payment_state',
    'receipt_state',
    'currency',
    'subtotal',
    'shipping_total',
    'total',
    'requested_delivery_date',
    'promised_delivery_date',
    'buyer_note',
    'seller_note',
    'decline_reason',
    'terms_version',
    'lock_version',
    'idempotency_key',
    'replenishment_rule_id',
    'sent_at',
    'accepted_at',
    'reserved_at',
    'cancelled_at',
    'completed_at',
])]
class SupplyOrder extends Model
{
    protected $table = 'sp_supply_orders';

    protected $attributes = [
        'state' => States::ORDER_REQUESTED,
        'payment_state' => States::PAYMENT_UNRECORDED,
        'receipt_state' => States::RECEIPT_NONE,
        'terms_version' => 1,
        'lock_version' => 0,
    ];

    protected function casts(): array
    {
        return [
            'subtotal' => 'float',
            'shipping_total' => 'float',
            'total' => 'float',
            'requested_delivery_date' => 'date',
            'promised_delivery_date' => 'date',
            'sent_at' => 'datetime',
            'accepted_at' => 'datetime',
            'reserved_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $order) {
            $order->public_id ??= (string) Str::uuid();
            $order->reference ??= self::nextReference();
        });
    }

    /** Human-readable, collision-checked reference, e.g. SP-A1B2C3. */
    public static function nextReference(): string
    {
        do {
            $candidate = 'SP-'.strtoupper(Str::random(6));
        } while (static::where('reference', $candidate)->exists());

        return $candidate;
    }

    public function lines()
    {
        return $this->hasMany(SupplyOrderLine::class)->orderBy('sort');
    }

    public function components()
    {
        return $this->hasMany(SupplyOrderComponent::class);
    }

    public function shipments()
    {
        return $this->hasMany(Shipment::class);
    }

    public function receipts()
    {
        return $this->hasMany(GoodsReceipt::class);
    }

    public function events()
    {
        return $this->hasMany(SupplyEvent::class)->orderBy('occurred_at')->orderBy('id');
    }

    public function isTerminal(): bool
    {
        return in_array($this->state, States::ORDER_TERMINAL, true);
    }

    public function hasParty(int $organizationId): bool
    {
        return $this->buyer_organization_id === $organizationId
            || $this->seller_organization_id === $organizationId;
    }

    public function sideFor(int $organizationId): ?string
    {
        return match ($organizationId) {
            $this->buyer_organization_id => 'buyer',
            $this->seller_organization_id => 'seller',
            default => null,
        };
    }
}
