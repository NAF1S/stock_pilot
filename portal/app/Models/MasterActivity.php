<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only audit trail of everything a master operator does: logins,
 * approvals, holds, cancellations and per-user switches.
 */
#[Fillable([
    'master_admin_id',
    'organization_id',
    'action',
    'before',
    'after',
    'ip',
])]
class MasterActivity extends \Illuminate\Database\Eloquent\Model
{
    public const UPDATED_AT = null;

    protected $table = 'sp_master_activity';

    protected function casts(): array
    {
        return [
            'before' => 'array',
            'after' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function masterAdmin(): BelongsTo
    {
        return $this->belongsTo(MasterAdmin::class);
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
