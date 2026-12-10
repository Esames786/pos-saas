<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDGE 0.9.1 (W8, owner 10 Dec 2026) — the Branch Server email alert (Cloud only).
 *
 *  - edge_branch_authority_leases: the per-branch alert EPISODE, written only by `edge:alerts:watch`
 *      alert_state               NULL | sick_seen | silent | sick
 *      alert_sent_at             when this episode's alert went out (NULL = nobody to tell, or not sent yet)
 *      alert_episode_started_at  when the problem started (last heartbeat for silent; first watch that saw it sick)
 *  - branches.edge_alert_emails: the Owner-only "Alert email" field on Settings → Offline Edge (comma-separated, at most 5).
 *    Written with the query builder, never touching branches.updated_at (that would mint a Branch Server config revision).
 *
 * Additive, nullable, no foreign key, no data rewrite. CLOUD_ONLY in the Edge manifest: the appliance never reads them.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    private const LEASE_COLUMNS = ['alert_state', 'alert_sent_at', 'alert_episode_started_at'];

    public function up(): void
    {
        $schema = Schema::connection($this->connection);
        if ($schema->hasTable('edge_branch_authority_leases') && ! $schema->hasColumn('edge_branch_authority_leases', 'alert_state')) {
            $schema->table('edge_branch_authority_leases', function (Blueprint $table) {
                $table->string('alert_state', 20)->nullable();
                $table->timestamp('alert_sent_at')->nullable();
                $table->timestamp('alert_episode_started_at')->nullable();
            });
        }
        if ($schema->hasTable('branches') && ! $schema->hasColumn('branches', 'edge_alert_emails')) {
            $schema->table('branches', function (Blueprint $table) {
                $table->string('edge_alert_emails', 500)->nullable();
            });
        }
    }

    public function down(): void
    {
        $schema = Schema::connection($this->connection);
        if ($schema->hasTable('edge_branch_authority_leases')) {
            $present = array_values(array_filter(self::LEASE_COLUMNS, fn ($c) => $schema->hasColumn('edge_branch_authority_leases', $c)));
            if ($present !== []) {
                $schema->table('edge_branch_authority_leases', fn (Blueprint $table) => $table->dropColumn($present));
            }
        }
        if ($schema->hasTable('branches') && $schema->hasColumn('branches', 'edge_alert_emails')) {
            $schema->table('branches', fn (Blueprint $table) => $table->dropColumn('edge_alert_emails'));
        }
    }
};
