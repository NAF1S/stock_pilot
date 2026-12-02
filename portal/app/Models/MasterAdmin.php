<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Foundation\Auth\User as Authenticatable;

/**
 * A platform operator. Deliberately a separate table and auth guard from
 * App\Models\User so no tenant — not even an organization admin — can ever
 * escalate into the master control plane.
 */
#[Fillable([
    'name',
    'email',
    'password',
    'is_active',
    'last_login_at',
    'credentials_changed_at',
])]
#[Hidden(['password', 'remember_token'])]
class MasterAdmin extends Authenticatable
{
    /** @var string */
    protected $table = 'sp_master_admins';

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_login_at' => 'datetime',
            'credentials_changed_at' => 'datetime',
        ];
    }

    public function isActive(): bool
    {
        return $this->is_active;
    }

    /**
     * A session is stale when it was established before the credentials last
     * changed. Compared as unix timestamps so it holds for every session
     * driver, including ones we cannot enumerate (file, cookie, redis).
     */
    public function rejectsSessionStamp(?int $stamp): bool
    {
        if ($this->credentials_changed_at === null) {
            return false;
        }

        return (int) $stamp < $this->credentials_changed_at->getTimestamp();
    }
}
