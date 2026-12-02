<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MasterActivity;
use App\Models\Organization;
use App\Services\Admin\MasterOrganizationService;
use App\Services\Admin\UsageMetrics;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OrganizationController extends Controller
{
    public function __construct(
        private UsageMetrics $metrics,
        private MasterOrganizationService $statusService,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $sort = (string) $request->get('sort', 'created_at');
        $direction = strtolower((string) $request->get('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        $allowedSorts = ['created_at', 'name', 'status'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'created_at';
        }

        $query = Organization::query()->select([
            'id', 'name', 'status', 'status_reason', 'status_changed_at',
            'approved_at', 'cancelled_at', 'currency', 'created_at',
        ]);

        if ($status = $request->get('status')) {
            if (in_array($status, Organization::STATUSES, true)) {
                $query->where('status', $status);
            }
        }

        if ($q = trim((string) $request->get('q', ''))) {
            $query->where('name', 'like', '%'.$q.'%');
        }

        $orgs = $query->orderBy($sort, $direction)->paginate((int) $request->get('per_page', 25));

        $maps = $this->metrics->byOrganization();

        $orgs->getCollection()->transform(fn (Organization $org) => $this->payload($org, $maps));

        return response()->json($orgs);
    }

    public function show(Organization $organization): JsonResponse
    {
        $usage = $this->metrics->forOrganization($organization);

        $users = $organization->users()
            ->orderBy('name')
            ->get(['id', 'name', 'email', 'role', 'is_active', 'last_login_at'])
            ->map(fn ($u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role,
                'is_active' => $u->is_active,
                'last_login_at' => $u->last_login_at,
            ]);

        $stores = $organization->stores()
            ->withoutGlobalScope('organization')
            ->orderBy('name')
            ->get(['id', 'name', 'store_url', 'plugin_version', 'is_active', 'revoked_at', 'last_seen_at', 'last_sync_at', 'last_error', 'sync_count'])
            ->map(fn ($s) => [
                'id' => $s->id,
                'name' => $s->name,
                'store_url' => $s->store_url,
                'plugin_version' => $s->plugin_version,
                'is_active' => $s->is_active,
                'revoked_at' => $s->revoked_at,
                'last_seen_at' => $s->last_seen_at,
                'last_sync_at' => $s->last_sync_at,
                'last_error' => $s->last_error,
                'sync_count' => $s->sync_count,
            ]);

        return response()->json([
            'organization' => $this->payload($organization, null, $usage),
            'users' => $users,
            'stores' => $stores,
            'activity' => $this->activityFeed($organization),
        ]);
    }

    public function status(
        Request $request,
        Organization $organization,
        MasterOrganizationService $service,
    ): JsonResponse {
        $data = $request->validate([
            'status' => 'required|string|in:'.implode(',', Organization::STATUSES),
            'reason' => 'nullable|string|max:255',
        ]);

        if (in_array($data['status'], ['on_hold', 'cancelled'], true) && empty($data['reason'])) {
            return response()->json([
                'error' => 'A reason is required when holding or cancelling a workspace.',
            ], 422);
        }

        $organization = $service->changeStatus(
            $organization,
            $data['status'],
            $data['reason'] ?? null,
            $request->user('master'),
            $request->ip(),
        );

        return response()->json(['organization' => $this->payload($organization, $this->metrics->byOrganization())]);
    }

    public function activity(Organization $organization): JsonResponse
    {
        return response()->json(['activity' => $this->activityFeed($organization)]);
    }

    private function activityFeed(Organization $organization): array
    {
        return MasterActivity::query()
            ->with('masterAdmin:id,name')
            ->where('organization_id', $organization->id)
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (MasterActivity $a) => [
                'id' => $a->id,
                'action' => $a->action,
                'master' => $a->masterAdmin?->name,
                'before' => $a->before,
                'after' => $a->after,
                'ip' => $a->ip,
                'created_at' => $a->created_at,
            ])
            ->all();
    }

    private function payload(Organization $org, ?array $maps = null, ?array $usage = null): array
    {
        if ($usage === null) {
            $usage = [];
            if ($maps !== null) {
                foreach ($maps as $key => $map) {
                    $usage[$key] = (int) ($map[$org->id] ?? 0);
                }
            }
        }

        return [
            'id' => $org->id,
            'name' => $org->name,
            'status' => $org->status,
            'status_reason' => $org->status_reason,
            'status_changed_at' => $org->status_changed_at,
            'approved_at' => $org->approved_at,
            'cancelled_at' => $org->cancelled_at,
            'currency' => $org->currency,
            'created_at' => $org->created_at,
            'usage' => [
                'users' => $usage['users'] ?? 0,
                'stores' => $usage['stores'] ?? 0,
                'items' => $usage['items'] ?? 0,
                'products' => $usage['products'] ?? 0,
                'orders' => $usage['orders'] ?? 0,
                'orders_30d' => $usage['orders_30d'] ?? 0,
            ],
        ];
    }
}
