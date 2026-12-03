<?php

namespace Tests\Feature;

use App\Marketplace\WhatsAppLink;
use App\Marketplace\WhatsAppNumber;
use Tests\TestCase;

class WhatsAppLinkTest extends TestCase
{
    private function number(): WhatsAppNumber
    {
        return WhatsAppNumber::fromInput('+8801712345678');
    }

    public function test_offer_link_carries_number_product_buyer_and_url(): void
    {
        $link = WhatsAppLink::forOffer(
            $this->number(),
            'Acme Leather',
            'Northern Traders',
            'Classic Long Wallet',
            'https://apigateway.live/app/sourcing?offer=abc-123',
        );

        $this->assertStringStartsWith('https://wa.me/8801712345678?text=', $link);

        $message = urldecode(substr($link, strpos($link, 'text=') + 5));

        $this->assertStringContainsString('Acme Leather', $message);
        $this->assertStringContainsString('Northern Traders', $message);
        $this->assertStringContainsString('Classic Long Wallet', $message);
        $this->assertStringContainsString('https://apigateway.live/app/sourcing?offer=abc-123', $message);
    }

    public function test_message_is_url_encoded_for_quotes_and_unicode(): void
    {
        $link = WhatsAppLink::forOffer(
            $this->number(),
            'Acme "Premium" Leather',
            'দোকান Traders',
            'Wallet & Belt — Combo',
            'https://apigateway.live/app/sourcing?offer=xyz',
        );

        // A raw & or quote would break the query string; the encoded form must not
        // contain unescaped spaces or ampersands before the encoded text.
        $this->assertStringNotContainsString(' ', $link);
        $this->assertStringContainsString('%26', $link); // & in the product name
        $this->assertStringContainsString('%E0%A6%A6', $link); // Bengali characters

        $message = urldecode(substr($link, strpos($link, 'text=') + 5));
        $this->assertStringContainsString('দোকান Traders', $message);
    }

    public function test_quantity_hint_is_included_when_provided(): void
    {
        $link = WhatsAppLink::forOffer(
            $this->number(),
            'Acme',
            'Buyer Co',
            'Wallet',
            'https://example.test/o/1',
            '50 pcs',
        );

        $this->assertStringContainsString('50%20pcs', $link);
    }

    public function test_order_link_names_the_reference(): void
    {
        $link = WhatsAppLink::forOrder(
            $this->number(),
            'Acme',
            'Buyer Co',
            'SP-ABC123',
            'https://example.test/purchases?order=1',
        );

        $message = urldecode(substr($link, strpos($link, 'text=') + 5));

        $this->assertStringContainsString('SP-ABC123', $message);
        $this->assertStringContainsString('https://example.test/purchases?order=1', $message);
    }

    public function test_no_internal_ids_are_exposed(): void
    {
        // The offer URL is the only identifier and it is the public UUID.
        $link = WhatsAppLink::forOffer(
            $this->number(),
            'Acme',
            'Buyer',
            'Wallet',
            'https://example.test/app/sourcing?offer=public-uuid',
        );

        $this->assertStringNotContainsString('organization_id', $link);
        $this->assertStringNotContainsString('source_id', $link);
    }
}
