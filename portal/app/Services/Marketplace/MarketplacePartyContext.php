<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Organization;
use App\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Resolves who is acting, on which side, in a two-party document.
 *
 * The marketplace is the one part of the app that cannot use
 * BelongsToOrganization: a supply order has a buyer AND a seller, and a buyer
 * must read rows belonging to another tenant. This service is the single place
 * that answers "is this organization a participant, and on which side?", so no
 * controller or job invents its own predicate.
 */
class MarketplacePartyContext
{
    /** The acting user's organization id, or abort. */
    public function organizationId(User $user): int
    {
        return (int) $user->organization_id;
    }

    /**
     * Load an order the caller participates in, or 404.
     *
     * 404 rather than 403 so a nonparticipant cannot distinguish "exists but
     * forbidden" from "does not exist".
     */
    public function orderFor(User $user, string $publicId): SupplyOrder
    {
        $orgId = $this->organizationId($user);

        $order = SupplyOrder::where('public_id', $publicId)
            ->where(fn ($q) => $q->where('buyer_organization_id', $orgId)
                ->orWhere('seller_organization_id', $orgId))
            ->first();

        if (! $order) {
            throw new NotFoundHttpException('Supply order not found.');
        }

        return $order;
    }

    public function requireSide(SupplyOrder $order, int $organizationId, string $side): void
    {
        if ($order->sideFor($organizationId) !== $side) {
            throw new NotFoundHttpException('Supply order not found.');
        }
    }

    /** Both parties must still be usable at execution time, not just at enqueue. */
    public function assertPartiesActive(SupplyOrder $order): void
    {
        $active = Organization::whereIn('id', [$order->buyer_organization_id, $order->seller_organization_id])
            ->where('status', Organization::STATUS_ACTIVE)
            ->count();

        if ($active < 2) {
            abort(422, 'One of the organizations on this order is no longer active.');
        }
    }

    /**
     * Offer lookup for a buyer: published, unexpired, seller active and not QA.
     * Draft/paused/archived offers are invisible outside the seller's own org.
     */
    public function discoverableOffer(string $publicId, int $viewerOrganizationId): SupplyOffer
    {
        $offer = SupplyOffer::where('public_id', $publicId)->first();

        if (! $offer) {
            throw new NotFoundHttpException('Supply offer not found.');
        }

        // The seller may always see their own draft.
        if ($offer->seller_organization_id === $viewerOrganizationId) {
            return $offer;
        }

        $seller = Organization::find($offer->seller_organization_id);

        $visible = $offer->isPublished()
            && $seller
            && $seller->isActive()
            && ! $seller->isQa()
            && $offer->seller_organization_id !== $viewerOrganizationId;

        if (! $visible) {
            throw new NotFoundHttpException('Supply offer not found.');
        }

        return $offer;
    }

    /**
     * Base query for every discovery surface: published offers from active,
     * non-QA sellers, excluding the viewer's own listings.
     */
    public function discoverableOfferQuery(int $viewerOrganizationId)
    {
        return SupplyOffer::query()
            ->where('state', States::OFFER_PUBLISHED)
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->where('seller_organization_id', '!=', $viewerOrganizationId)
            ->whereIn('seller_organization_id', function ($q) {
                $q->select('id')->from('sp_organizations')
                    ->where('status', Organization::STATUS_ACTIVE)
                    ->where('is_qa', false);
            });
    }
}
