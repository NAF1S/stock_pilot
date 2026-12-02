<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A pending one-time-code challenge for the master panel.
 *
 * Covers both sign-in and password reset, segregated by `purpose`: a code
 * issued to sign in can never be spent on a password reset, and the reverse.
 *
 * The six digits are never stored — only a bcrypt hash — so a database leak
 * does not hand anyone a login. A challenge is dead once it is consumed,
 * expired, or has burned through its attempt budget.
 */
#[Fillable([
    'master_admin_id',
    'purpose',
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

    public const PURPOSE_LOGIN = 'login';

    public const PURPOSE_RESET = 'reset';

    protected $table = 'sp_master_login_challenges';

    /** @var array<string, mixed> */
    protected $attributes = [
        'purpose' => self::PURPOSE_LOGIN,
    ];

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

    public function hasPurpose(string $purpose): bool
    {
        return $this->purpose === $purpose;
    }
}
