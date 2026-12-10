<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * EDGE 0.9.1 SELF-HEAL (W2, contract K4) — the returnable cache remembers the Cloud's cursor of its last package, so the
 * next `returnable/refresh` asks only for what changed (`since`). Opaque to the appliance; a Cloud-signed list of the
 * population (about 6 bytes per mirrored sale — MEDIUMTEXT so a busy branch never overflows). NULL = no cursor = the
 * next pull is a full package. Additive + idempotent; Edge-owned.
 */
return new class extends Migration
{
    protected $connection = 'tenant';

    public function up(): void
    {
        if (! Schema::connection($this->connection)->hasColumn('edge_local_meta', 'returnable_cache_cursor')) {
            Schema::connection($this->connection)->table('edge_local_meta', fn (Blueprint $t) => $t->mediumText('returnable_cache_cursor')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::connection($this->connection)->hasColumn('edge_local_meta', 'returnable_cache_cursor')) {
            Schema::connection($this->connection)->table('edge_local_meta', fn (Blueprint $t) => $t->dropColumn('returnable_cache_cursor'));
        }
    }
};
