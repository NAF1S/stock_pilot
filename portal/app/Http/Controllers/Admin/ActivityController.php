<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MasterActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ActivityController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = MasterActivity::query()
            ->with(['masterAdmin:id,name', 'organization:id,name']);

        if ($action = $request->get('action')) {
            $query->where('action', 'like', $action.'%');
        }

        $activity = $query
            ->orderByDesc('id')
            ->paginate((int) $request->get('per_page', 50));

        $activity->getCollection()->transform(fn (MasterActivity $a) => [
            'id' => $a->id,
            'action' => $a->action,
            'master' => $a->masterAdmin?->name,
            'organization' => $a->organization?->name,
            'organization_id' => $a->organization_id,
            'before' => $a->before,
            'after' => $a->after,
            'ip' => $a->ip,
            'created_at' => $a->created_at,
        ]);

        return response()->json($activity);
    }
}
