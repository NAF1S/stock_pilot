<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Marketplace\SupplierReview;
use App\Models\Marketplace\SupplyOrder;
use App\Services\Marketplace\MarketplacePartyContext;
use App\Services\Marketplace\SupplierMetrics;
use App\Services\Marketplace\SupplyEventWriter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Verified supplier reviews.
 *
 * Only the buyer, only once, and only after the order is completed — a review is
 * evidence of a real transaction, not a rating anyone can leave. The aggregate is
 * recomputed from published reviews, so hiding one removes it from the score.
 */
class ReviewController extends Controller
{
    public function __construct(
        private MarketplacePartyContext $parties,
        private SupplierMetrics $metrics,
    ) {}

    public function store(Request $request, string $publicId): JsonResponse
    {
        $order = $this->parties->orderFor($request->user(), $publicId);
        $this->parties->requireSide($order, (int) $request->user()->organization_id, 'buyer');

        if ($order->state !== States::ORDER_COMPLETED) {
            abort(422, 'You can review a supplier only after the order is completed.');
        }

        if (SupplierReview::where('supply_order_id', $order->id)->exists()) {
            abort(422, 'This order has already been reviewed.');
        }

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'communication_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'accuracy_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'packaging_rating' => ['nullable', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $review = SupplierReview::create($data + [
            'supply_order_id' => $order->id,
            'buyer_organization_id' => $order->buyer_organization_id,
            'seller_organization_id' => $order->seller_organization_id,
            'state' => 'published',
            'created_by' => $request->user()->id,
        ]);

        // Refresh the cached aggregate the ranker reads.
        $this->metrics->refreshForOrganization($order->seller_organization_id);

        SupplyEventWriter::record($order, [
            'action' => 'reviewed',
            'acting_org' => $order->buyer_organization_id,
            'after' => ['rating' => (int) $review->rating],
        ]);

        return response()->json(['review' => $this->payload($review)], 201);
    }

    public function index(Request $request, int $organizationId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        // Reviews are public to the network, but only for suppliers that appear
        // in discovery (active, non-QA). Otherwise their existence leaks a tenant.
        $this->parties->discoverableOfferQuery($orgId)
            ->where('seller_organization_id', $organizationId)
            ->firstOrFail();

        $page = SupplierReview::where('seller_organization_id', $organizationId)
            ->where('state', 'published')
            ->orderByDesc('created_at')
            ->paginate(20);

        $page->getCollection()->transform(fn (SupplierReview $r) => $this->payload($r));

        return response()->json($page);
    }

    private function payload(SupplierReview $review): array
    {
        return [
            'rating' => (int) $review->rating,
            'communication_rating' => $review->communication_rating !== null ? (int) $review->communication_rating : null,
            'accuracy_rating' => $review->accuracy_rating !== null ? (int) $review->accuracy_rating : null,
            'packaging_rating' => $review->packaging_rating !== null ? (int) $review->packaging_rating : null,
            'comment' => $review->comment,
            'created_at' => $review->created_at,
        ];
    }
}
