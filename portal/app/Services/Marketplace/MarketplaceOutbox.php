<?php

namespace App\Services\Marketplace;

use App\Models\Marketplace\SupplyOutboxMessage;

/**
 * Transactional outbox.
 *
 * Business changes enqueue a message in the same transaction; delivery happens
 * afterwards. A failed email can therefore never roll back an accepted order or
 * a stock movement, and a crash between commit and send still leaves the message
 * pending for the next drain.
 */
class MarketplaceOutbox
{
    /**
     * @param  string  $dedupeKey  unique per aggregate+version+type, so a retried
     *                             request does not enqueue twice
     */
    public static function enqueue(
        string $eventType,
        string $aggregateType,
        string|int $aggregateId,
        string $dedupeKey,
        array $payload = [],
    ): SupplyOutboxMessage {
        return SupplyOutboxMessage::firstOrCreate(
            ['dedupe_key' => $dedupeKey],
            [
                'event_type' => $eventType,
                'aggregate_type' => $aggregateType,
                'aggregate_id' => (string) $aggregateId,
                'payload' => $payload,
                'available_at' => now(),
            ],
        );
    }

    public static function key(string ...$parts): string
    {
        return substr(hash('sha256', implode('|', $parts)), 0, 100);
    }
}
