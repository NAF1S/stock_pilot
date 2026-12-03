<?php

namespace App\Marketplace;

/**
 * Builds the outbound WhatsApp chat URL.
 *
 * The message names the offer and carries the canonical portal link so the
 * supplier knows which listing the buyer means before typing anything. URLs are
 * absolute and environment-correct; no internal IDs are ever exposed.
 */
final class WhatsAppLink
{
    /**
     * @param  string  $buyerName  the buyer's business name, for the greeting
     * @param  string|null  $offerUrl  absolute public URL for the offer
     * @param  string|null  $quantityHint  e.g. "50 pcs"
     */
    public static function forOffer(
        WhatsAppNumber $number,
        string $supplierName,
        string $buyerName,
        string $offerTitle,
        ?string $offerUrl = null,
        ?string $quantityHint = null,
    ): string {
        $lines = [sprintf('Hi %s, %s is interested in %s%s.', $supplierName, $buyerName, $offerTitle, $quantityHint ? ' ('.$quantityHint.')' : '')];

        if ($offerUrl) {
            $lines[] = 'Details: '.$offerUrl;
        }

        return $number->waMe().'?text='.rawurlencode(implode("\n", $lines));
    }

    public static function forOrder(
        WhatsAppNumber $number,
        string $supplierName,
        string $buyerName,
        string $orderReference,
        ?string $orderUrl = null,
    ): string {
        $lines = [sprintf('Hi %s, %s here about supply order %s.', $supplierName, $buyerName, $orderReference)];

        if ($orderUrl) {
            $lines[] = $orderUrl;
        }

        return $number->waMe().'?text='.rawurlencode(implode("\n", $lines));
    }
}
