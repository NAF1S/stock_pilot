<?php

namespace App\Services\Marketplace;

use App\Marketplace\States;
use App\Models\Marketplace\ReplenishmentRule;
use App\Models\Marketplace\ReplenishmentRun;
use App\Models\Marketplace\SourcingNeed;
use App\Models\Marketplace\SourcingOption;
use App\Models\Marketplace\SupplyOffer;
use App\Models\Marketplace\SupplyOrder;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Guarded supplier automation.
 *
 * The default posture is that a machine may *prepare* a request but only sends
 * it when every configured limit passes. Each run records its exact inputs and
 * blocking reasons, and the same deterministic trigger key cannot produce two
 * requests.
 *
 * It never pays, never accepts a counteroffer, never substitutes a supplier the
 * buyer did not allow, and never marks goods received.
 */
class ReplenishmentAutomation
{
    public function __construct(
        private ReplenishmentPlanner $planner,
        private SupplierMatcher $matcher,
        private SupplierRanker $ranker,
        private SupplyOrderService $orders,
    ) {}

    /**
     * Compute (and optionally persist) the plan for a rule's target.
     *
     * @return array{plan: array<string, mixed>, options: list<array<string, mixed>>}
     */
    public function preview(ReplenishmentRule $rule): array
    {
        $plan = $this->planner->plan($rule->entity_type, (int) $rule->entity_id, [
            'cover_days' => (int) $rule->cover_days,
            'review_period_days' => (int) $rule->review_period_days,
            'service_level' => (float) $rule->service_level,
            'lead_time_days' => $this->shortestLeadTime($rule),
            'budget_cap' => $rule->max_order_budget,
        ]);

        $plan['currency'] = $this->currencyFor($rule);

        $options = $this->matcher->options(
            $plan,
            (int) $rule->organization_id,
            $this->supplierPriority($rule),
            (bool) $rule->allow_fallback_supplier,
        );

        // Automation must never invent a supplier outside the approved list.
        if ($this->supplierPriority($rule) !== [] && ! $rule->allow_fallback_supplier) {
            $options = array_values(array_filter($options, fn ($o) => $o['is_favorite']));
        }

        return ['plan' => $plan, 'options' => $this->ranker->rank($options), 'rejected' => array_values(array_filter($options, fn ($o) => ! $o['eligible']))];
    }

    /**
     * Execute one rule. Returns the recorded run (sent, draft, blocked or skipped).
     */
    public function run(ReplenishmentRule $rule, string $trigger, bool $dryRun = false): ReplenishmentRun
    {
        $runKey = MarketplaceOutbox::key('run', (string) $rule->id, $trigger);

        // One run per deterministic trigger, however often the scheduler fires.
        if ($existing = ReplenishmentRun::where('trigger_key', $runKey)->first()) {
            return $existing;
        }

        $preview = $this->preview($rule);
        $plan = $preview['plan'];
        $best = $preview['options'][0] ?? null;

        $reasons = $this->blockingReasons($rule, $plan, $best);
        $warnings = $this->warnings($plan, $best);

        if ($best === null) {
            // If every offer was rejected for a specific commercial reason, say
            // what it was instead of a vague "no eligible supplier".
            $rejected = $preview['rejected'] ?? [];

            if (collect($rejected)->contains(fn ($o) => in_array('over_budget', $o['rejection_reasons'] ?? [], true))) {
                $reasons[] = 'order_budget_exceeded';
            }

            if (! in_array('order_budget_exceeded', $reasons, true)) {
                $reasons[] = 'no_eligible_supplier';
            }
        }

        $outcome = match (true) {
            $dryRun => States::RUN_PREVIEW,
            $reasons !== [] => States::RUN_BLOCKED,
            $rule->mode === States::RULE_AUTO => States::RUN_SENT,
            default => States::RUN_DRAFT,
        };

        if ($outcome === States::RUN_SENT) {
            return $this->send($rule, $runKey, $plan, $best, $warnings);
        }

        return ReplenishmentRun::create([
            'trigger_key' => $runKey,
            'rule_id' => $rule->id,
            'outcome' => $outcome,
            'reason_codes' => array_values(array_unique(array_merge($reasons, $warnings))),
            'input_snapshot' => ['plan' => $plan, 'best' => $best],
            'actor' => 'automation',
        ]);
    }

    private function send(ReplenishmentRule $rule, string $runKey, array $plan, array $best, array $warnings = []): ReplenishmentRun
    {
        return DB::transaction(function () use ($rule, $runKey, $plan, $best, $warnings) {
            $offer = SupplyOffer::find($best['offer_id']);

            if (! $offer) {
                return ReplenishmentRun::create([
                    'trigger_key' => $runKey,
                    'rule_id' => $rule->id,
                    'outcome' => States::RUN_BLOCKED,
                    'reason_codes' => ['offer_unavailable'],
                    'input_snapshot' => ['plan' => $plan, 'best' => $best],
                    'actor' => 'automation',
                ]);
            }

            $buyer = User::where('organization_id', $rule->organization_id)->where('role', 'admin')->first()
                ?? User::where('organization_id', $rule->organization_id)->first();

            if (! $buyer) {
                return ReplenishmentRun::create([
                    'trigger_key' => $runKey,
                    'rule_id' => $rule->id,
                    'outcome' => States::RUN_BLOCKED,
                    'reason_codes' => ['no_buyer_user'],
                    'input_snapshot' => ['plan' => $plan, 'best' => $best],
                    'actor' => 'automation',
                ]);
            }

            $order = $this->orders->request($buyer, $offer, [
                'qty' => $best['quantity'],
                'delivery_date' => $plan['order_by_date'] ?? null,
                'note' => 'Automatically prepared by replenishment rule #'.$rule->id,
                'idempotency_key' => 'rule-'.$rule->id.'-'.$runKey,
            ]);

            $order->forceFill(['origin' => 'rule', 'replenishment_rule_id' => $rule->id])->save();

            $rule->forceFill(['last_run_at' => now()])->save();

            SupplyEventWriter::record($order, [
                'action' => 'automation_sent',
                'actor_kind' => 'automation',
                'acting_org' => $rule->organization_id,
                'after' => ['rule_id' => $rule->id, 'score' => $best['score']],
            ]);

            return ReplenishmentRun::create([
                'trigger_key' => $runKey,
                'rule_id' => $rule->id,
                'outcome' => States::RUN_SENT,
                'reason_codes' => array_values(array_unique($warnings)),
                'input_snapshot' => ['plan' => $plan, 'best' => $best],
                'supply_order_public_id' => $order->public_id,
                'actor' => 'automation',
            ]);
        });
    }

    /**
     * Every reason the machine is not allowed to act. Returns an empty list only
     * when a send is permitted.
     *
     * @return list<string>
     */
    public function blockingReasons(ReplenishmentRule $rule, array $plan, ?array $best): array
    {
        $reasons = [];

        if ($rule->paused) {
            $reasons[] = 'rule_paused';
        }

        if (! config('marketplace.enabled_automation')) {
            $reasons[] = 'automation_disabled';
        }

        $buyerOrg = Organization::find($rule->organization_id);

        if (! $buyerOrg || ! $buyerOrg->isActive()) {
            $reasons[] = 'buyer_inactive';
        }

        if ($rule->require_fresh_forecast) {
            $age = $plan['forecast_generated_at']
                ? Carbon::parse($plan['forecast_generated_at'])->diffInHours(now())
                : null;

            if ($plan['forecast_model'] === null) {
                $reasons[] = 'forecast_missing';
            } elseif ($age === null || $age > (int) $rule->forecast_max_age_hours) {
                $reasons[] = 'forecast_stale';
            }
        }

        if ((float) $plan['required_qty'] <= 0) {
            $reasons[] = 'no_need';
        }

        if ($best === null) {
            $reasons[] = 'no_eligible_supplier';
        }

        if ($rule->max_unit_price !== null && $best !== null && (float) $best['unit_price'] > (float) $rule->max_unit_price + 1e-6) {
            $reasons[] = 'unit_price_over_cap';
        }

        if ($rule->max_order_qty !== null && $best !== null && (float) $best['quantity'] > (float) $rule->max_order_qty + 1e-6) {
            $reasons[] = 'quantity_over_cap';
        }

        if ($rule->max_order_budget !== null && $best !== null && (float) $best['landed_total'] > (float) $rule->max_order_budget + 1e-6) {
            $reasons[] = 'order_budget_exceeded';
        }

        if ($rule->max_lead_time_days !== null && $best !== null && (int) $best['lead_time_days'] > (int) $rule->max_lead_time_days) {
            $reasons[] = 'lead_time_too_long';
        }

        // NOTE: a late arrival is deliberately NOT a blocker. If an item is
        // already at zero, every possible arrival is "after the stockout" — hard
        // blocking would make restocking impossible exactly when it matters most.
        // Lateness is recorded as a warning on the run instead.

        if ($this->hasOpenRequest($rule)) {
            $reasons[] = 'open_request_exists';
        }

        if ($this->inCooldown($rule)) {
            $reasons[] = 'cooldown_active';
        }

        if ($this->rollingSpendExceeded($rule)) {
            $reasons[] = 'rolling_spend_exceeded';
        }

        return array_values(array_unique($reasons));
    }

    /**
     * Non-blocking observations: things the buyer should know about a send that
     * was nevertheless allowed. Kept separate from blocking reasons so the run
     * outcome stays honest.
     *
     * @return list<string>
     */
    public function warnings(array $plan, ?array $best): array
    {
        $warnings = [];

        if ($best !== null && ! $best['arrives_in_time']) {
            $warnings[] = 'arrives_after_stockout';
        }

        if (($plan['confidence'] ?? 'unknown') === 'low') {
            $warnings[] = 'low_confidence_forecast';
        }

        return $warnings;
    }

    private function hasOpenRequest(ReplenishmentRule $rule): bool
    {
        return SupplyOrder::where('buyer_organization_id', $rule->organization_id)
            ->whereIn('state', [States::ORDER_REQUESTED, States::ORDER_COUNTERED, States::ORDER_ACCEPTED, States::ORDER_RESERVED, States::ORDER_PARTIALLY_SHIPPED])
            ->exists();
    }

    private function inCooldown(ReplenishmentRule $rule): bool
    {
        if (! $rule->last_run_at) {
            return false;
        }

        return Carbon::parse($rule->last_run_at)->addHours((int) $rule->min_hours_between_requests)->isFuture();
    }

    private function rollingSpendExceeded(ReplenishmentRule $rule): bool
    {
        if ($rule->max_rolling_spend === null) {
            return false;
        }

        $spent = SupplyOrder::where('buyer_organization_id', $rule->organization_id)
            ->where('created_at', '>=', now()->subDays((int) $rule->rolling_spend_days))
            ->whereNotIn('state', [States::ORDER_CANCELLED, States::ORDER_DECLINED, States::ORDER_EXPIRED])
            ->sum('total');

        return (float) $spent >= (float) $rule->max_rolling_spend;
    }

    /**
     * Persist a need + its ranked options so the UI can show a stable, explainable
     * recommendation rather than recomputing on every page load.
     */
    public function persistPlan(int $organizationId, array $plan, array $options, array $settings = []): SourcingNeed
    {
        return DB::transaction(function () use ($organizationId, $plan, $options, $settings) {
            $need = SourcingNeed::updateOrCreate(
                [
                    'organization_id' => $organizationId,
                    'entity_type' => $plan['entity_type'],
                    'entity_id' => $plan['entity_id'],
                ],
                [
                    'effective_available' => $plan['effective_available'],
                    'daily_demand' => $plan['daily_demand'],
                    'horizon_demand' => $plan['horizon_demand'],
                    'safety_buffer' => $plan['safety_buffer'],
                    'inbound_qty' => $plan['inbound_qty'],
                    'required_qty' => $plan['required_qty'],
                    'projected_stockout_on' => $plan['projected_stockout_on'],
                    'order_by_date' => $plan['order_by_date'] ?? null,
                    'risk_level' => $plan['risk_level'],
                    'currency' => $settings['currency'] ?? 'BDT',
                    'budget_cap' => $plan['budget_cap'],
                    'lead_time_days' => $plan['lead_time_days'],
                    'review_period_days' => $plan['review_period_days'],
                    'cover_days' => $plan['cover_days'],
                    'service_level' => $plan['service_level'],
                    'forecast_model' => $plan['forecast_model'],
                    'forecast_generated_at' => $plan['forecast_generated_at'],
                    'confidence' => $plan['confidence'],
                    'inputs' => $plan['inputs'],
                    'algorithm_version' => 'plan-v1',
                    'computed_at' => now(),
                    'expires_at' => now()->addHours(6),
                ],
            );

            // Options are derived rows: replacing them is safe and keeps the
            // recommendation snapshot in lock-step with this computation.
            $need->options()->delete();

            foreach ($options as $option) {
                SourcingOption::create([
                    'sourcing_need_id' => $need->id,
                    'offer_id' => $option['offer_id'],
                    'quantity' => $option['quantity'],
                    'unit_price' => $option['unit_price'],
                    'shipping' => $option['shipping'],
                    'landed_total' => $option['landed_total'],
                    'expected_arrival_on' => $option['expected_arrival_on'],
                    'arrives_in_time' => $option['arrives_in_time'],
                    'eligible' => true,
                    'rejection_reasons' => [],
                    'score' => $option['score'] ?? null,
                    'rank' => $option['rank'] ?? null,
                    'score_components' => $option['score_components'] ?? null,
                    'input_snapshot' => ['plan' => $plan],
                ]);
            }

            return $need->fresh('options');
        });
    }

    private function supplierPriority(ReplenishmentRule $rule): array
    {
        return collect($rule->supplier_ids ?? [])->map(fn ($v) => (int) $v)->all();
    }

    private function shortestLeadTime(ReplenishmentRule $rule): int
    {
        $ids = $this->supplierPriority($rule);

        $query = SupplyOffer::where('state', States::OFFER_PUBLISHED);

        if ($ids !== []) {
            $query->whereIn('seller_organization_id', $ids);
        }

        return (int) ($query->min('lead_time_days') ?? 0);
    }

    private function currencyFor(ReplenishmentRule $rule): string
    {
        return (string) (Organization::find($rule->organization_id)?->currency ?? 'BDT');
    }
}
