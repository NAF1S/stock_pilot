<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MasterActivity;
use App\Models\Organization;
use App\Services\Admin\UsageMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The master overview: how many workspaces exist, how much of the product each
 * one actually uses, who is waiting for approval, and who is drifting.
 */
class DashboardController extends Controller
{
    public function __construct(private UsageMetrics $metrics)
    {
    }

    public function overview(Request $request): JsonResponse
    {
        $maps = $this->metrics->byOrganization();

        $pendingQueue = Organization::query()
            ->where('status', Organization::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->limit(10)
            ->get(['id', 'name', 'status', 'created_at'])
            ->map(fn (Organization $org) => [
                'id' => $org->id,
                'name' => $org->name,
                'status' => $org->status,
                'created_at' => $org->created_at,
                'users' => (int) ($maps['users'][$org->id] ?? 0),
                'stores' => (int) ($maps['stores'][$org->id] ?? 0),
                'items' => (int) ($maps['items'][$org->id] ?? 0),
            ]);

        return response()->json([
            'totals' => $this->metrics->totals(),
            'pending_queue' => $pendingQueue,
            'at_risk' => $this->metrics->atRisk(),
            'signups' => $this->metrics->signupSeries(14),
            'recent_activity' => MasterActivity::query()
                ->with(['masterAdmin:id,name', 'organization:id,name'])
                ->orderByDesc('id')
                ->limit(10)
                ->get()
                ->map(fn (MasterActivity $a) => [
                    'id' => $a->id,
                    'action' => $a->action,
                    'master' => $a->masterAdmin?->name,
                    'organization' => $a->organization?->name,
                    'organization_id' => $a->organization_id,
                    'created_at' => $a->created_at,
                ]),
        ]);
    }
}
