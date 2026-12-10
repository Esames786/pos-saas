<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDGE 0.9.1 SELF-HEAL (W1 / K1) — the heartbeat loop's WRITE probe.
 *
 * 10 Dec 2026: the local InnoDB `sales_orders` broke and mysqld died on every insert while `SELECT 1` still answered between
 * restarts — a read-only probe would have called that database healthy. Every heartbeat-loop iteration therefore upserts ONE
 * row here (singleton_guard = 1) on its own short-timeout connection; a crash-class error or a dropped connection during that
 * write classifies the database as `corrupt` (health block on the beat, `can_take_over = false`, heal.request for the self-heal
 * task). Appliance-local, one row, never synced, never read by business code. Additive + idempotent; Edge-owned.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        if (Schema::connection($this->connection)->hasTable('edge_local_health_probe')) {
            return;
        }
        Schema::connection($this->connection)->create('edge_local_health_probe', function (Blueprint $t) {
            $t->id();
            $t->unsignedTinyInteger('singleton_guard')->default(1)->unique();
            $t->dateTime('probed_at', 6)->nullable();
            $t->unsignedBigInteger('probe_count')->default(0);
            $t->unsignedInteger('probe_pid')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::connection($this->connection)->dropIfExists('edge_local_health_probe');
    }
};
