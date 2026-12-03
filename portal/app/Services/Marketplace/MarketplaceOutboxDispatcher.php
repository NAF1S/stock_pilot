<?php

namespace App\Services\Marketplace;

use App\Mail\SupplyNetworkNotice;
use App\Models\Marketplace\SupplyOutboxMessage;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Drains the supply-network outbox.
 *
 * Business changes enqueue a message in the same transaction; this delivers them
 * afterwards. That ordering is the whole point: a failed email can never roll
 * back an accepted order or a stock movement, and a crash between commit and send
 * leaves the message pending rather than lost.
 *
 * Delivery is idempotent — a delivered row is never re-sent, and the unique
 * dedupe key stops a retried request from enqueueing a second copy.
 */
class MarketplaceOutboxDispatcher
{
    /**
     * @return array{sent: int, failed: int, skipped: int}
     */
    public function drain(int $limit = 50): array
    {
        $sent = 0;
        $failed = 0;
        $skipped = 0;

        $messages = SupplyOutboxMessage::whereNull('delivered_at')
            ->whereNull('failed_at')
            ->where(fn ($q) => $q->whereNull('available_at')->orWhere('available_at', '<=', now()))
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($messages as $message) {
            try {
                if ($this->deliver($message)) {
                    $message->forceFill(['delivered_at' => now(), 'last_error' => null])->save();
                    $sent++;
                } else {
                    // Nothing to send to (no recipient) — do not retry forever.
                    $message->forceFill([
                        'delivered_at' => now(),
                        'last_error' => 'no_recipient',
                    ])->save();
                    $skipped++;
                }
            } catch (Throwable $e) {
                $attempts = (int) $message->attempts + 1;

                $message->forceFill([
                    'attempts' => $attempts,
                    'last_error' => substr($e->getMessage(), 0, 500),
                    // Give up eventually so one bad message cannot clog the queue.
                    'failed_at' => $attempts >= 5 ? now() : null,
                    'available_at' => now()->addMinutes(min(60, 2 ** $attempts)),
                ])->save();

                $failed++;
                report($e);
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'skipped' => $skipped];
    }

    /** @return bool false when there is nobody to notify */
    private function deliver(SupplyOutboxMessage $message): bool
    {
        $payload = $message->payload ?? [];

        $orderPublicId = $message->aggregate_type === 'supply_order'
            ? (string) $message->aggregate_id
            : ($payload['order'] ?? null);

        if (! $orderPublicId) {
            return false;
        }

        $order = SupplyOrder::where('public_id', $orderPublicId)->first();

        if (! $order) {
            return false;
        }

        $recipientOrgId = $this->recipientFor($message->event_type, $order);

        if (! $recipientOrgId) {
            return false;
        }

        $to = $this->emailFor($recipientOrgId);

        if (! $to) {
            return false;
        }

        [$subject, $heading, $intro, $url] = $this->copy($message->event_type, $order);

        Mail::to($to)->send(new SupplyNetworkNotice(
            subjectLine: $subject,
            heading: $heading,
            intro: $intro,
            rows: [
                ['label' => 'Reference', 'value' => $order->reference],
                ['label' => 'Status', 'value' => str_replace('_', ' ', $order->state)],
                ['label' => 'Total', 'value' => $order->currency.' '.number_format((float) $order->total, 2)],
            ],
            url: $url,
        ));

        return true;
    }

    /**
     * Who needs to hear about this event.
     *
     * A request goes to the seller; everything after acceptance is the buyer's
     * business, except the seller also wants to know when goods were received.
     */
    private function recipientFor(string $eventType, SupplyOrder $order): ?int
    {
        return match ($eventType) {
            'supply.requested' => $order->seller_organization_id,
            'supply.accepted' => $order->buyer_organization_id,
            default => $order->buyer_organization_id,
        };
    }

    private function emailFor(int $organizationId): ?string
    {
        $org = Organization::find($organizationId);

        if (! $org || ! $org->isActive()) {
            return null; // never email a held/cancelled workspace
        }

        return User::where('organization_id', $organizationId)
            ->where('role', 'admin')
            ->where('is_active', true)
            ->orderBy('id')
            ->value('email');
    }

    /** @return array{0: string, 1: string, 2: string, 3: string} */
    private function copy(string $eventType, SupplyOrder $order): array
    {
        return match ($eventType) {
            'supply.requested' => [
                'New supply request '.$order->reference,
                'You have a new supply request',
                'Another business asked to buy from you on StockPilot. Review the terms and accept, counter, or decline.',
                rtrim((string) config('app.url'), '/').'/app/selling?tab=orders',
            ],
            'supply.accepted' => [
                'Supply order '.$order->reference.' accepted',
                'Your supply order was accepted',
                'The supplier accepted your request and reserved the stock. Track the shipment from Purchases.',
                rtrim((string) config('app.url'), '/').'/app/purchases',
            ],
            default => [
                'Supply order '.$order->reference.' updated',
                'Supply order update',
                'There is a change to your supply order.',
                rtrim((string) config('app.url'), '/').'/app/purchases',
            ],
        };
    }
}
