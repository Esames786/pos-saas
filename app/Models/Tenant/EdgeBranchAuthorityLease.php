<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

/**
 * OFFLINE EDGE — the Cloud-side per-branch mutation lease (P0 single-writer authority).
 * Timestamps are the CLOUD clock; the appliance never compares them with its own.
 *
 * EDGE 0.9.1 (K1 + K2): + what the Branch Server last said about its own database (edge_health / _reason / _at) and the
 * Owner's Detach (detached_at / detached_by_user_id / detach_reason). While detached, the branch is never fenced.
 */
class EdgeBranchAuthorityLease extends Model
{
    protected $connection = 'tenant';

    protected $table = 'edge_branch_authority_leases';

    public const HOLDER_CLOUD = 'cloud';
    public const HOLDER_EDGE = 'edge';

    public const EDGE_STANDBY = 'standby';
    public const EDGE_LOCAL_ACTIVE = 'local_active';
    public const EDGE_HANDING_BACK = 'handing_back';

    /** K1 — the stored health (the appliance's `down` and `corrupt` are both `sick`). */
    public const HEALTH_OK = 'ok';
    public const HEALTH_SICK = 'sick';
    public const HEALTH_HEALING = 'healing';

    protected $guarded = [];

    protected $casts = [
        'branch_id' => 'integer',
        'heartbeat_seq' => 'integer',
        'lease_ttl_seconds' => 'integer',
        'last_heartbeat_at' => 'datetime',
        'expires_at' => 'datetime',
        'fenced_at' => 'datetime',
        'released_at' => 'datetime',
        'edge_health_at' => 'datetime',
        'detached_at' => 'datetime',
        'detached_by_user_id' => 'integer',
    ];

    public function isReleased(): bool
    {
        return $this->released_at !== null;
    }

    public function isExpired(): bool
    {
        return $this->expires_at === null || $this->expires_at->lte(now());
    }

    /** K2 — the Owner detached this branch from its Branch Server (the Cloud is never fenced while this holds). */
    public function isDetached(): bool
    {
        return $this->detached_at !== null;
    }
}
