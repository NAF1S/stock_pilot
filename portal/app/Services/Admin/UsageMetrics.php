<?php

namespace App\Services\Admin;

use App\Models\Organization;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Per-organization usage counters for the master dashboard.
 *
 * Deliberately raw grouped queries instead of withCount(): the related models
 * carry the BelongsToOrganization global scope, which would silently filter
 * rows whenever a tenant session is also present in the same request. A wrong
 * number here mis-bills a customer, so correctness beats brevity.
 */
class UsageMetrics
{
    /**
     * One grouped count per metric, six queries total regardless of how many
     * organizations exist.
     *
     * @return array<string, Collection<int, int>>
     */
    public function byOrganization(): array
    {
        return [
            'users' => $this->count('sp_users'),
            'stores' => $this->count('sp_store_connections', fn ($q) => $q->where('is_active', true)),
            'items' => $this->count('sp_items', fn ($q) => $q->whereNull('deleted_at')),
            'products' => $this->count('sp_products', fn ($q) => $q->whereNull('deleted_at')),
            'orders' => $this->count('sp_orders'),
            'orders_30d' => $this->count('sp_orders', fn ($q) => $q->where('order_created_at', '>=', now()->subDays(30))),
        ];
    }

    /** Usage counters for a single organization. */
    public function forOrganization(Organization $org): array
    {
        $maps = $this->byOrganization();

        $out = [];
        foreach ($maps as $key => $map) {
            $out[$key] = (int) ($map[$org->id] ?? 0);
        }

        return $out;
    }

    /** Platform-wide totals plus a by-status breakdown. */
    public function totals(): array
    {
        $maps = $this->byOrganization();

        $byStatus = Organization::query()
            ->selectRaw('status, COUNT(*) as c')
            ->groupBy('status')
            ->pluck('c', 'status');

        return [
            'organizations' => (int) Organization::query()->count(),
            'by_status' => [
                'pending' => (int) ($byStatus['pending'] ?? 0),
                'active' => (int) ($byStatus['active'] ?? 0),
                'on_hold' => (int) ($byStatus['on_hold'] ?? 0),
                'cancelled' => (int) ($byStatus['cancelled'] ?? 0),
            ],
            'users' => (int) $maps['users']->sum(),
            'stores' => (int) $maps['stores']->sum(),
            'items' => (int) $maps['items']->sum(),
            'products' => (int) $maps['products']->sum(),
            'orders' => (int) $maps['orders']->sum(),
            'orders_30d' => (int) $maps['orders_30d']->sum(),
        ];
    }

    /**
     * Organizations that are approved but show no real usage (no shop connected
     * or no orders ever) — the ones to chase before they churn.
     *
     * @return array<int, array<string, mixed>>
     */
    public function atRisk(int $limit = 10): array
    {
        $maps = $this->byOrganization();

        return Organization::query()
            ->where('status', Organization::STATUS_ACTIVE)
            ->orderBy('created_at')
            ->get(['id', 'name', 'created_at'])
            ->map(fn (Organization $org) => [
                'id' => $org->id,
                'name' => $org->name,
                'created_at' => $org->created_at,
                'stores' => (int) ($maps['stores'][$org->id] ?? 0),
                'orders' => (int) ($maps['orders'][$org->id] ?? 0),
                'items' => (int) ($maps['items'][$org->id] ?? 0),
            ])
            ->filter(fn (array $row) => $row['stores'] === 0 || $row['orders'] === 0)
            ->take($limit)
            ->values()
            ->all();
    }

    /** Daily signup counts for the last $days days, oldest first, gaps filled. */
    public function signupSeries(int $days = 14): array
    {
        $since = now()->subDays($days - 1)->startOfDay();

        $counts = Organization::query()
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as d, COUNT(*) as c')
            ->groupBy('d')
            ->pluck('c', 'd');

        $series = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $since->copy()->addDays($i);
            $key = $day->toDateString();
            $series[] = ['date' => $key, 'count' => (int) ($counts[$key] ?? 0)];
        }

        return $series;
    }

    private function count(string $table, ?callable $filter = null): Collection
    {
        $query = DB::table($table)
            ->selectRaw('organization_id, COUNT(*) as c')
            ->whereNotNull('organization_id')
            ->groupBy('organization_id');

        if ($filter) {
            $filter($query);
        }

        return $query->pluck('c', 'organization_id');
    }
}
