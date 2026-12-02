<?php

namespace App\Services\Admin;

use App\Models\MasterActivity;
use App\Models\MasterAdmin;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Allowed organization status transitions, their side effects, and the
 * immediate revocation of access that makes a "hold" take effect now rather
 * than when a 120-minute session happens to expire.
 */
class MasterOrganizationService
{
    /**
     * pending   -> active      approve
     * pending   -> cancelled   reject a signup
     * active    -> on_hold     suspend for non-payment
     * active    -> cancelled   terminate
     * on_hold   -> active      restore
     * on_hold   -> cancelled   terminate
     * cancelled -> active      re-subscribe
     */
    private const TRANSITIONS = [
        'pending' => ['active', 'cancelled'],
        'active' => ['on_hold', 'cancelled'],
        'on_hold' => ['active', 'cancelled'],
        'cancelled' => ['active'],
    ];

    public function canTransition(string $from, string $to): bool
    {
        return in_array($to, self::TRANSITIONS[$from] ?? [], true);
    }

    /**
     * Apply a status change, writing an audit row and killing sessions when
     * access is withdrawn.
     *
     * @throws ValidationException when the transition is not allowed
     */
    public function changeStatus(
        Organization $org,
        string $to,
        ?string $reason,
        MasterAdmin $master,
        ?string $ip = null,
    ): Organization {
        $from = $org->status;

        if ($from === $to) {
            return $org;
        }

        if (! $this->canTransition($from, $to)) {
            throw ValidationException::withMessages([
                'status' => "Cannot move a workspace from {$from} to {$to}.",
            ]);
        }

        $before = $this->snapshot($org);

        $org->status = $to;
        $org->status_reason = in_array($to, ['on_hold', 'cancelled'], true) ? $reason : null;
        $org->status_changed_at = now();

        if ($to === Organization::STATUS_ACTIVE) {
            $org->approved_at = $org->approved_at ?? now();
            $org->cancelled_at = null;
        }

        if ($to === Organization::STATUS_CANCELLED) {
            $org->cancelled_at = now();
        }

        $org->save();

        if (! $org->isUsable()) {
            $this->revokeAccess($org);
        }

        MasterActivity::create([
            'master_admin_id' => $master->id,
            'organization_id' => $org->id,
            'action' => 'org.'.$to,
            'before' => $before,
            'after' => $this->snapshot($org),
            'ip' => $ip,
        ]);

        return $org;
    }

    /** Enable or disable one member of an organization. */
    public function setUserActive(Organization $org, User $user, bool $active, MasterAdmin $master, ?string $ip = null): User
    {
        abort_if((int) $user->organization_id !== (int) $org->id, 404);

        $user->is_active = $active;
        $user->save();

        MasterActivity::create([
            'master_admin_id' => $master->id,
            'organization_id' => $org->id,
            'action' => $active ? 'user.activated' : 'user.deactivated',
            'before' => ['user_id' => $user->id, 'email' => $user->email, 'is_active' => ! $active],
            'after' => ['user_id' => $user->id, 'email' => $user->email, 'is_active' => $active],
            'ip' => $ip,
        ]);

        return $user;
    }

    /**
     * Delete every live session and API token for the organization's members.
     * This is what makes a hold immediate.
     */
    public function revokeAccess(Organization $org): void
    {
        $userIds = DB::table('sp_users')
            ->where('organization_id', $org->id)
            ->pluck('id');

        if ($userIds->isEmpty()) {
            return;
        }

        if (Schema::hasTable('sessions')) {
            DB::table('sessions')->whereIn('user_id', $userIds)->delete();
        }

        if (Schema::hasTable('personal_access_tokens')) {
            PersonalAccessToken::query()
                ->where('tokenable_type', User::class)
                ->whereIn('tokenable_id', $userIds)
                ->delete();
        }
    }

    private function snapshot(Organization $org): array
    {
        return [
            'status' => $org->status,
            'status_reason' => $org->status_reason,
            'approved_at' => $org->approved_at?->toIso8601String(),
            'cancelled_at' => $org->cancelled_at?->toIso8601String(),
        ];
    }
}
