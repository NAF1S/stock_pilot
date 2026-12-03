<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\SourcingNeed;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Organization;
use App\Models\StockoutRisk;
use App\Services\Marketplace\ReplenishmentAutomation;
use App\Services\Marketplace\ReplenishmentPlanner;
use App\Services\Marketplace\SupplierMatcher;
use App\Services\Marketplace\SupplierRanker;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Buyer sourcing: which inventory needs supply, and from whom.
 *
 * The list is assembled from entities that already carry a stored stockout risk,
 * so it reflects the forecasting pipeline rather than a second, competing guess.
 */
class SourcingController extends Controller
{
    public function __construct(
        private ReplenishmentPlanner $planner,
        private SupplierMatcher $matcher,
        private SupplierRanker $ranker,
        private ReplenishmentAutomation $automation,
    ) {}

    /** Replenishment queue: stored risks for this org, enriched with the plan. */
    public function plans(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $query = StockoutRisk::where('organization_id', $orgId)
            ->orderByRaw("CASE risk_level WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END")
            ->orderByRaw('days_until_stockout IS NULL')
            ->orderBy('days_until_stockout');

        if ($request->filled('risk_level')) {
            $query->where('risk_level', $request->string('risk_level')->toString());
        }

        if ($request->filled('entity_type')) {
            $query->where('entity_type', $request->string('entity_type')->toString());
        }

        $risks = $query->limit(100)->get();

        $rows = $risks->map(function (StockoutRisk $risk) use ($orgId) {
            $need = SourcingNeed::where('organization_id', $orgId)
                ->where('entity_type', $risk->entity_type)
                ->where('entity_id', $risk->entity_id)
                ->first();

            $entity = $risk->entity_type === 'item'
                ? \App\Models\Item::where('organization_id', $orgId)->find($risk->entity_id)
                : \App\Models\Product::where('organization_id', $orgId)->find($risk->entity_id);

            return [
                'entity_type' => $risk->entity_type,
                'entity_id' => $risk->entity_id,
                'entity_name' => $entity?->name,
                'entity_sku' => $entity?->sku,
                'unit' => $risk->entity_type === 'item' ? ($entity?->unit) : 'pcs',
                'image_url' => $entity?->image_url,
                'current_stock' => (float) $risk->current_stock,
                'daily_burn_rate' => (float) $risk->daily_burn_rate,
                'days_until_stockout' => $risk->days_until_stockout,
                'risk_level' => $risk->risk_level,
                'estimated_stockout_date' => $risk->estimated_stockout_date,
                'model_version' => $risk->model_version,
                'calculated_at' => $risk->calculated_at,
                'need_public_id' => $need?->public_id,
                'required_qty' => $need?->required_qty,
                'order_by_date' => $need?->order_by_date,
                'confidence' => $need?->confidence,
                'computed_at' => $need?->computed_at,
            ];
        });

        return response()->json([
            'data' => $rows,
            'currency' => Organization::find($orgId)?->currency ?? 'BDT',
        ]);
    }

    /** Compute (or recompute) the plan for one entity and rank its suppliers. */
    public function compute(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $data = $request->validate([
            'entity_type' => ['required', 'in:item,product'],
            'entity_id' => ['required', 'integer', 'min:1'],
            'cover_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'review_period_days' => ['nullable', 'integer', 'min:0', 'max:90'],
            'service_level' => ['nullable', 'numeric', 'min:0.5', 'max:0.999'],
            'budget_cap' => ['nullable', 'numeric', 'min:0'],
        ]);

        $entity = $data['entity_type'] === 'item'
            ? \App\Models\Item::where('organization_id', $orgId)->find($data['entity_id'])
            : \App\Models\Product::where('organization_id', $orgId)->find($data['entity_id']);

        abort_unless($entity, 404);

        $org = Organization::findOrFail($orgId);

        $plan = $this->planner->plan($data['entity_type'], (int) $data['entity_id'], [
            'cover_days' => $data['cover_days'] ?? config('marketplace.planning.default_cover_days', 30),
            'review_period_days' => $data['review_period_days'] ?? config('marketplace.planning.default_review_days', 7),
            'service_level' => $data['service_level'] ?? config('marketplace.planning.default_service_level', 0.95),
            'budget_cap' => $data['budget_cap'] ?? null,
            // The horizon must cover supplier lead time. Passing 0 here would make
            // every offer look "late" and exclude the entire catalogue from the
            // comparison the buyer just asked for. Use the fastest eligible lead
            // time; the matcher still judges each offer on its own lead time.
            'lead_time_days' => $this->shortestLeadTime($orgId),
        ]);

        $plan['currency'] = $org->currency;

        // Favorites come from this buyer's rules, not from a global ranking boost.
        $priority = ReplenishmentRule::where('organization_id', $orgId)->get()
            ->flatMap(fn ($r) => $r->supplier_ids ?? [])
            ->map(fn ($v) => (int) $v)->unique()->values()->all();

        $options = $this->matcher->options($plan, $orgId, $priority, true);
        $ranked = $this->ranker->rank($options);

        $need = $this->automation->persistPlan($orgId, $plan, $ranked, [
            'currency' => $org->currency,
            'budget_cap' => $data['budget_cap'] ?? null,
        ]);

        return response()->json([
            'plan' => $plan,
            'need' => $need,
            'options' => $need->options()->with([])->get()->map(fn ($option) => $this->optionPayload($option))->values(),
            'rejected' => array_values(array_filter($options, fn ($o) => ! $o['eligible'])),
        ]);
    }

    /** Fastest declared lead time across discoverable offers for this buyer. */
    private function shortestLeadTime(int $orgId): int
    {
        return (int) (\App\Models\Marketplace\SupplyOffer::query()
            ->where('state', States::OFFER_PUBLISHED)
            ->where('seller_organization_id', '!=', $orgId)
            ->min('lead_time_days') ?? 0);
    }

    public function options(Request $request, string $publicId): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $need = SourcingNeed::where('public_id', $publicId)->where('organization_id', $orgId)->firstOrFail();

        return response()->json([
            'need' => $need,
            'options' => $need->options()->get()->map(fn ($option) => $this->optionPayload($option))->values(),
        ]);
    }

    private function optionPayload($option): array
    {
        $offer = SupplyOffer::find($option->offer_id);
        $seller = $offer ? Organization::find($offer->seller_organization_id) : null;

        return [
            'offer_public_id' => $offer?->public_id,
            'offer_id' => $option->offer_id,
            'title' => $offer?->title,
            'seller_organization_id' => $offer?->seller_organization_id,
            'seller_name' => $seller?->name,
            'image_url' => $offer ? app(\App\Services\Marketplace\OfferImageService::class)->displayUrl($offer) : null,
            'quantity' => (float) $option->quantity,
            'unit_price' => (float) $option->unit_price,
            'shipping' => (float) $option->shipping,
            'landed_total' => (float) $option->landed_total,
            'expected_arrival_on' => $option->expected_arrival_on,
            'arrives_in_time' => (bool) $option->arrives_in_time,
            'score' => $option->score !== null ? (float) $option->score : null,
            'rank' => $option->rank,
            'score_components' => $option->score_components,
            'currency' => $offer?->currency,
            'unit' => $offer?->unit,
            'lead_time_days' => $offer?->lead_time_days,
        ];
    }
}
