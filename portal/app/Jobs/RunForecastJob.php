<?php

namespace App\Jobs;

use App\Models\ComputeRun;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

class RunForecastJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public int $timeout = 60;

    /** @var list<int> */
    public array $backoff = [10, 30];

    public function __construct(public int $computeRunId)
    {
    }

    public function handle(): void
    {
        $run = ComputeRun::find($this->computeRunId);

        if (! $run || in_array($run->status, ['succeeded', 'failed'], true)) {
            return;
        }

        $url = config('services.modal.train_url');
        $token = config('services.modal.train_token');

        if (! $url || ! $token) {
            $run->update([
                'status' => 'failed',
                'error' => 'Modal training is not configured (MODAL_TRAIN_URL / MODAL_TRAIN_TOKEN).',
                'finished_at' => now(),
            ]);

            return;
        }

        $run->update([
            'status' => 'running',
            'started_at' => $run->started_at ?? now(),
            'error' => null,
        ]);

        try {
            $response = Http::timeout(30)->acceptJson()->post($url, [
                'token' => $token,
                'compute_run_id' => $run->id,
                'organization_id' => $run->organization_id,
                'store_id' => $this->storeId($run->organization_id),
                'periods' => $this->horizonPeriods($run->organization_id),
                'engine' => 'auto',
            ]);
        } catch (\Throwable $e) {
            $run->update([
                'status' => 'failed',
                'error' => 'Could not reach Modal: '.$e->getMessage(),
                'finished_at' => now(),
            ]);

            throw $e;
        }

        if (! $response->successful()) {
            $run->update([
                'status' => 'failed',
                'error' => 'Modal trigger failed: '.$response->body(),
                'finished_at' => now(),
            ]);
        }
    }

    /**
     * The organization's actual store, not a hardcoded 1.
     *
     * A multi-store tenant was previously always forecast against store 1, which
     * silently attributes one store's demand to another.
     */
    private function storeId(int $organizationId): int
    {
        $store = \App\Models\StoreConnection::withoutGlobalScope('organization')
            ->where('organization_id', $organizationId)
            ->orderByDesc('is_active')
            ->orderBy('id')
            ->first();

        // Preserve the old behaviour only when the tenant has no store at all.
        return (int) ($store?->id ?? 1);
    }

    /**
     * Forecast far enough ahead for replenishment to act on it.
     *
     * A 14-day horizon cannot cover a supplier lead time plus review period plus
     * target cover, so the sourcing planner would run off the end of the series.
     * Derive it from the buyer's own rules, clamped to a sane maximum.
     */
    private function horizonPeriods(int $organizationId): int
    {
        $maxHorizon = (int) config('marketplace.planning.max_horizon_days', 180);

        $rules = \App\Models\Marketplace\ReplenishmentRule::where('organization_id', $organizationId)->get();

        $fromRules = $rules->max(fn ($rule) => (int) $rule->cover_days + (int) $rule->review_period_days) ?? 0;

        $lead = (int) (\App\Models\Marketplace\SupplyOffer::query()
            ->where('state', \App\Marketplace\States::OFFER_PUBLISHED)
            ->where('seller_organization_id', '!=', $organizationId)
            ->max('lead_time_days') ?? 0);

        return max(14, min($maxHorizon, $fromRules + $lead));
    }

    public function failed(\Throwable $e): void
    {
        ComputeRun::find($this->computeRunId)?->update([
            'status' => 'failed',
            'error' => $e->getMessage(),
            'finished_at' => now(),
        ]);
    }
}
