<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\User;
use App\Services\Admin\MasterOrganizationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Controls one member account inside a workspace. This is how a master can
 * freeze a single person without halting the whole organization.
 */
class UserController extends Controller
{
    public function setActive(
        Request $request,
        Organization $organization,
        int $user,
        MasterOrganizationService $service,
    ): JsonResponse {
        $data = $request->validate([
            'is_active' => 'required|boolean',
        ]);

        $member = User::query()
            ->withoutGlobalScope('organization')
            ->where('organization_id', $organization->id)
            ->findOrFail($user);

        $member = $service->setUserActive(
            $organization,
            $member,
            (bool) $data['is_active'],
            $request->user('master'),
            $request->ip(),
        );

        return response()->json([
            'user' => [
                'id' => $member->id,
                'name' => $member->name,
                'email' => $member->email,
                'role' => $member->role,
                'is_active' => $member->is_active,
            ],
        ]);
    }
}
