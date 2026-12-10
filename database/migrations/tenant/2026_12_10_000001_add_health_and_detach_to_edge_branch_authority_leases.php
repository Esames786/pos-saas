<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDGE 0.9.1 SELF-HEAL (W7, contracts K1 + K2) — the Cloud-side branch lease learns two more facts.
 *
 *  - HEALTH (K1): what the Branch Server last said about its own database on a heartbeat (`health` block):
 *      edge_health         ok | sick | healing   (the appliance's `down` and `corrupt` are both stored as `sick`)
 *      edge_health_reason  its plain reason (<= 190 chars), or NULL
 *      edge_health_at      when the Cloud last received a valid health block (Cloud clock)
 *    A heartbeat WITHOUT the block (a 0.9.0 appliance) leaves all three unchanged, so they stay NULL = "unknown".
 *  - DETACH (K2): the Owner's "Detach" on Settings → Offline Edge:
 *      detached_at, detached_by_user_id, detach_reason
 *    While detached_at is set the Cloud is never fenced for this branch (EdgeAuthorityLeaseService::blocksCloud answers
 *    false first) and a heartbeat can never undo it; only Re-attach clears the three columns.
 *
 * Additive, nullable, no foreign key, no data rewrite (a branch without a paired Branch Server has no row at all).
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const COLUMNS = ['edge_health', 'edge_health_reason', 'edge_health_at', 'detached_at', 'detached_by_user_id', 'detach_reason'];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('edge_branch_authority_leases') || $schema->hasColumn('edge_branch_authority_leases', 'edge_health')) {
            return;
        }
        $schema->table('edge_branch_authority_leases', function (Blueprint $table) {
            $table->string('edge_health', 10)->nullable()->after('release_reason');
            $table->string('edge_health_reason', 190)->nullable()->after('edge_health');
            $table->timestamp('edge_health_at')->nullable()->after('edge_health_reason');
            $table->timestamp('detached_at')->nullable()->after('edge_health_at');
            $table->unsignedBigInteger('detached_by_user_id')->nullable()->after('detached_at');
            $table->string('detach_reason', 190)->nullable()->after('detached_by_user_id');
        });
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if (! $schema->hasTable('edge_branch_authority_leases')) {
            return;
        }
        $present = array_values(array_filter(self::COLUMNS, fn ($c) => $schema->hasColumn('edge_branch_authority_leases', $c)));
        if ($present !== []) {
            $schema->table('edge_branch_authority_leases', fn (Blueprint $table) => $table->dropColumn($present));
        }
    }
};
