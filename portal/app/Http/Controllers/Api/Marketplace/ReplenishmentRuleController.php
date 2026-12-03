<?php

namespace App\Http\Controllers\Api\Marketplace;

use App\Http\Controllers\Controller;
use App\Marketplace\States;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\ReplenishmentRun;
use App\Models\Organization;
use App\Services\Marketplace\ReplenishmentAutomation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Replenishment rules and the guarded automation controls.
 *
 * `preview` is always safe: it computes and records what *would* happen without
 * sending anything. The organization-wide pause is exposed here too, because a
 * buyer must be able to stop all automation in one action.
 */
class ReplenishmentRuleController extends Controller
{
    public function __construct(private ReplenishmentAutomation $automation) {}

    public function index(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        $rules = ReplenishmentRule::where('organization_id', $orgId)->orderBy('id')->get();

        return response()->json([
            'rules' => $rules->map(fn ($r) => $this->payload($r)),
            'automation_enabled' => (bool) config('marketplace.enabled_automation'),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $data = $this->validated($request);

        $this->assertOwnsEntity($orgId, $data['entity_type'], (int) $data['entity_id']);

        $exists = ReplenishmentRule::where('organization_id', $orgId)
            ->where('entity_type', $data['entity_type'])
            ->where('entity_id', $data['entity_id'])
            ->exists();

        if ($exists) {
            abort(422, 'This inventory item already has a replenishment rule.');
        }

        $rule = ReplenishmentRule::create($data + [
            'organization_id' => $orgId,
            'created_by' => $request->user()->id,
        ]);

        return response()->json(['rule' => $this->payload($rule)], 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $rule = ReplenishmentRule::where('organization_id', $orgId)->findOrFail($id);

        $data = $this->validated($request, true);

        // Only an admin can turn automation on; a manager may still edit limits.
        if (($data['mode'] ?? null) === States::RULE_AUTO && $request->user()->role !== 'admin') {
            abort(403, 'Only an administrator can enable automatic ordering.');
        }

        $rule->fill($data)->save();

        return response()->json(['rule' => $this->payload($rule->fresh())]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        ReplenishmentRule::where('organization_id', $orgId)->findOrFail($id)->delete();

        return response()->json(['ok' => true]);
    }

    /** Dry run: compute the exact request that would be sent, or why not. */
    public function preview(Request $request, int $id): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $rule = ReplenishmentRule::where('organization_id', $orgId)->findOrFail($id);

        $preview = $this->automation->preview($rule);
        $best = $preview['options'][0] ?? null;

        return response()->json([
            'plan' => $preview['plan'],
            'best_option' => $best,
            'alternatives' => array_slice($preview['options'], 1, 5),
            'blocking_reasons' => $this->automation->blockingReasons($rule, $preview['plan'], $best),
            'would_send' => $this->automation->blockingReasons($rule, $preview['plan'], $best) === []
                && $rule->mode === States::RULE_AUTO,
        ]);
    }

    public function pause(Request $request, int $id): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $rule = ReplenishmentRule::where('organization_id', $orgId)->findOrFail($id);

        $rule->forceFill(['paused' => ! $rule->paused])->save();

        return response()->json(['rule' => $this->payload($rule->fresh())]);
    }

    /** Organization-wide kill switch for every rule. */
    public function pauseAll(Request $request): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;

        ReplenishmentRule::where('organization_id', $orgId)->update(['paused' => true]);

        return response()->json(['ok' => true]);
    }

    public function runs(Request $request, int $id): JsonResponse
    {
        $orgId = (int) $request->user()->organization_id;
        $rule = ReplenishmentRule::where('organization_id', $orgId)->findOrFail($id);

        return response()->json([
            'runs' => ReplenishmentRun::where('rule_id', $rule->id)
                ->orderByDesc('created_at')->limit(50)->get()
                ->map(fn ($r) => [
                    'outcome' => $r->outcome,
                    'reason_codes' => $r->reason_codes,
                    'supply_order_public_id' => $r->supply_order_public_id,
                    'created_at' => $r->created_at,
                ]),
        ]);
    }

    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        return $request->validate([
            'entity_type' => [$required, Rule::in(['item', 'product'])],
            'entity_id' => [$required, 'integer', 'min:1'],
            'mode' => ['sometimes', Rule::in([States::RULE_OFF, States::RULE_SUGGEST, States::RULE_AUTO])],
            'supplier_ids' => ['nullable', 'array'],
            'supplier_ids.*' => ['integer', 'min:1'],
            'allow_fallback_supplier' => ['sometimes', 'boolean'],
            'cover_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'review_period_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'service_level' => ['sometimes', 'numeric', 'min:0.5', 'max:0.999'],
            'max_lead_time_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'max_unit_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_order_qty' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_order_budget' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'max_rolling_spend' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'rolling_spend_days' => ['sometimes', 'integer', 'min:1', 'max:365'],
            'min_hours_between_requests' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'forecast_max_age_hours' => ['sometimes', 'integer', 'min:1', 'max:720'],
            'require_fresh_forecast' => ['sometimes', 'boolean'],
        ]);
    }

    private function assertOwnsEntity(int $orgId, string $type, int $id): void
    {
        $model = $type === 'item'
            ? \App\Models\Item::where('organization_id', $orgId)->find($id)
            : \App\Models\Product::where('organization_id', $orgId)->find($id);

        abort_unless($model, 422, 'You can only create a rule for your own inventory.');
    }

    private function payload(ReplenishmentRule $rule): array
    {
        return [
            'id' => $rule->id,
            'entity_type' => $rule->entity_type,
            'entity_id' => $rule->entity_id,
            'mode' => $rule->mode,
            'supplier_ids' => $rule->supplier_ids ?? [],
            'allow_fallback_supplier' => $rule->allow_fallback_supplier,
            'cover_days' => $rule->cover_days,
            'review_period_days' => $rule->review_period_days,
            'service_level' => (float) $rule->service_level,
            'max_lead_time_days' => $rule->max_lead_time_days,
            'max_unit_price' => $rule->max_unit_price,
            'max_order_qty' => $rule->max_order_qty,
            'max_order_budget' => $rule->max_order_budget,
            'max_rolling_spend' => $rule->max_rolling_spend,
            'rolling_spend_days' => $rule->rolling_spend_days,
            'min_hours_between_requests' => $rule->min_hours_between_requests,
            'forecast_max_age_hours' => $rule->forecast_max_age_hours,
            'require_fresh_forecast' => $rule->require_fresh_forecast,
            'paused' => $rule->paused,
            'last_run_at' => $rule->last_run_at,
            'currency' => Organization::find($rule->organization_id)?->currency,
        ];
    }
}
