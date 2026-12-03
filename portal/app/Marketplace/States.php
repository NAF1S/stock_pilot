<?php

namespace App\Marketplace;

/**
 * Closed sets for the marketplace lifecycle.
 *
 * These live in code rather than as SQL enums so a new intermediate state
 * (dispute, partial, return) is not a table rewrite on MySQL. Every consumer —
 * policies, controllers, UI payloads — reads these constants.
 */
final class States
{
    // ---- supply order -------------------------------------------------
    public const ORDER_REQUESTED = 'requested';

    public const ORDER_COUNTERED = 'countered';

    public const ORDER_ACCEPTED = 'accepted';

    public const ORDER_RESERVED = 'reserved';

    public const ORDER_PARTIALLY_SHIPPED = 'partially_shipped';

    public const ORDER_SHIPPED = 'shipped';

    public const ORDER_RECEIVED = 'received';

    public const ORDER_COMPLETED = 'completed';

    public const ORDER_DECLINED = 'declined';

    public const ORDER_CANCELLED = 'cancelled';

    public const ORDER_EXPIRED = 'expired';

    public const ORDER_STATES = [
        self::ORDER_REQUESTED,
        self::ORDER_COUNTERED,
        self::ORDER_ACCEPTED,
        self::ORDER_RESERVED,
        self::ORDER_PARTIALLY_SHIPPED,
        self::ORDER_SHIPPED,
        self::ORDER_RECEIVED,
        self::ORDER_COMPLETED,
        self::ORDER_DECLINED,
        self::ORDER_CANCELLED,
        self::ORDER_EXPIRED,
    ];

    /** Terminal states never transition again. */
    public const ORDER_TERMINAL = [
        self::ORDER_COMPLETED,
        self::ORDER_DECLINED,
        self::ORDER_CANCELLED,
        self::ORDER_EXPIRED,
    ];

    /**
     * Legal transitions. Anything absent is a 422, never a silent no-op — a
     * double-click must be idempotent at the operation layer, not by ignoring
     * an illegal state change here.
     *
     * @var array<string, list<string>>
     */
    public const ORDER_TRANSITIONS = [
        self::ORDER_REQUESTED => [self::ORDER_COUNTERED, self::ORDER_ACCEPTED, self::ORDER_DECLINED, self::ORDER_CANCELLED, self::ORDER_EXPIRED],
        self::ORDER_COUNTERED => [self::ORDER_ACCEPTED, self::ORDER_DECLINED, self::ORDER_CANCELLED, self::ORDER_EXPIRED],
        self::ORDER_ACCEPTED => [self::ORDER_RESERVED, self::ORDER_CANCELLED],
        self::ORDER_RESERVED => [self::ORDER_PARTIALLY_SHIPPED, self::ORDER_SHIPPED, self::ORDER_CANCELLED],
        self::ORDER_PARTIALLY_SHIPPED => [self::ORDER_SHIPPED, self::ORDER_RECEIVED],
        self::ORDER_SHIPPED => [self::ORDER_PARTIALLY_SHIPPED, self::ORDER_RECEIVED],
        self::ORDER_RECEIVED => [self::ORDER_COMPLETED],
        self::ORDER_COMPLETED => [],
        self::ORDER_DECLINED => [],
        self::ORDER_CANCELLED => [],
        self::ORDER_EXPIRED => [],
    ];

    // ---- offer --------------------------------------------------------
    public const OFFER_DRAFT = 'draft';

    public const OFFER_PUBLISHED = 'published';

    public const OFFER_PAUSED = 'paused';

    public const OFFER_ARCHIVED = 'archived';

    public const OFFER_STATES = [
        self::OFFER_DRAFT,
        self::OFFER_PUBLISHED,
        self::OFFER_PAUSED,
        self::OFFER_ARCHIVED,
    ];

    // ---- supplier profile ---------------------------------------------
    public const PROFILE_DRAFT = 'draft';

    public const PROFILE_PUBLISHED = 'published';

    public const PROFILE_PAUSED = 'paused';

    // ---- payment ------------------------------------------------------
    public const PAYMENT_UNRECORDED = 'unrecorded';

    public const PAYMENT_PENDING = 'pending';

    public const PAYMENT_PARTIAL = 'partial';

    public const PAYMENT_PAID = 'paid';

    public const PAYMENT_REFUNDED = 'refunded';

    // ---- receipt ------------------------------------------------------
    public const RECEIPT_NONE = 'none';

    public const RECEIPT_PARTIAL = 'partial';

    public const RECEIPT_COMPLETE = 'complete';

    // ---- offer image --------------------------------------------------
    public const IMAGE_NONE = 'none';

    public const IMAGE_PENDING = 'pending';

    public const IMAGE_READY = 'ready';

    public const IMAGE_DEGRADED = 'degraded';

    // ---- availability visibility --------------------------------------
    public const AVAILABILITY_HIDDEN = 'hidden';

    public const AVAILABILITY_IN_STOCK = 'in_stock';

    public const AVAILABILITY_RANGE = 'range';

    public const AVAILABILITY_EXACT = 'exact';

    // ---- WhatsApp visibility ------------------------------------------
    public const WHATSAPP_PUBLIC = 'public';

    public const WHATSAPP_ON_REQUEST = 'on_request';

    public const WHATSAPP_HIDDEN = 'hidden';

    public const WHATSAPP_VISIBILITIES = [
        self::WHATSAPP_PUBLIC,
        self::WHATSAPP_ON_REQUEST,
        self::WHATSAPP_HIDDEN,
    ];

    // ---- replenishment -------------------------------------------------
    public const RULE_OFF = 'off';

    public const RULE_SUGGEST = 'suggest';

    public const RULE_AUTO = 'auto';

    public const RUN_SENT = 'sent';

    public const RUN_DRAFT = 'draft';

    public const RUN_BLOCKED = 'blocked';

    public const RUN_SKIPPED = 'skipped';

    public const RUN_PREVIEW = 'preview';

    public static function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::ORDER_TRANSITIONS[$from] ?? [], true);
    }
}
