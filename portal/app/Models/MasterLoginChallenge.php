<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending second-factor challenge for a master login.
 *
 * The six digits are never stored — only a bcrypt hash — so a database leak
 * does not hand anyone a login. A challenge is dead once it is consumed,
 * expired, or has burned through its attempt budget.
 */
#[Fillable([
    'master_admin_id',
    'code_hash',
    'expires_at',
    'consumed_at',
    'attempts',
    'ip',
    'user_agent',
])]
class MasterLoginChallenge extends \Illuminate\Database\Eloquent\Model
{
    public const MAX_ATTEMPTS = 5;

    public const TTL_MINUTES = 10;

    protected $table = 'sp_master_login_challenges';

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'attempts' => 'integer',
        ];
    }

    public function masterAdmin(): BelongsTo
    {
        return $this->belongsTo(MasterAdmin::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }

    public function isConsumed(): bool
    {
        return $this->consumed_at !== null;
    }

    public function isExhausted(): bool
    {
        return $this->attempts >= self::MAX_ATTEMPTS;
    }

    public function isUsable(): bool
    {
        return ! $this->isConsumed() && ! $this->isExpired() && ! $this->isExhausted();
    }
}
