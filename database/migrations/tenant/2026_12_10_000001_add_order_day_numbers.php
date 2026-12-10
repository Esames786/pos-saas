<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ORDER-DAY-NO-1 — the short "order number of the day" a client's old software printed (DI-129 = the 129th Dine In
 * order of that day), asked for on 10 Dec 2026.
 *
 *   sales_orders.day_no            "DI-129" / "TA-5" / "DL-12" / "QS-3" — given once, when the order is made, and kept
 *                                  (a cancelled order keeps its number, so a number is never handed out twice). NULL on
 *                                  every order made before this change and on orders an Edge appliance makes.
 *   sales_orders.day_no_date       the counting day the number belongs to (the business clock less 6 hours, so a night's
 *                                  service past midnight keeps one count; the count restarts at 06:00).
 *   order_day_counters             one row per branch + order type: the counting day and the last number handed out.
 *                                  The allocator locks that one row, so two counters can never get the same number.
 *                                  Seeded here for every branch so the first order after deploy only updates a row.
 *   receipt_layout_settings.show_day_no   Edit Layout switch (bill / KOT / reminder), OFF by default — no ticket changes
 *                                  on deploy. The number is given whether the switch is on or not.
 *
 * The long receipt number (sale_no HS-… / SO-…) is untouched.
 */
return new class extends Migration
{
    private const ORDER_TYPES = ['dine_in', 'takeaway', 'delivery', 'quick_sale'];

    public function up(): void
    {
        $schema = Schema::connection('tenant');

        $schema->table('sales_orders', function (Blueprint $table) use ($schema) {
            if (! $schema->hasColumn('sales_orders', 'day_no')) {
                // No AFTER: added at the end, MySQL 8 adds both columns INSTANT (no copy of the big orders table).
                $table->string('day_no', 12)->nullable();
            }
            if (! $schema->hasColumn('sales_orders', 'day_no_date')) {
                $table->date('day_no_date')->nullable();
            }
        });
        if (! $schema->hasIndex('sales_orders', 'sales_orders_day_no_index')) {
            $schema->table('sales_orders', fn (Blueprint $table) => $table->index('day_no'));
        }

        if (! $schema->hasTable('order_day_counters')) {
            $schema->create('order_day_counters', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('branch_id');
                $table->string('order_type', 20);
                $table->date('number_day')->nullable();
                $table->unsignedInteger('last_no')->default(0);
                $table->timestamps();
                $table->unique(['branch_id', 'order_type'], 'order_day_counters_branch_type_unique');
            });
        }

        if ($schema->hasTable('branches')) {
            $now = now();
            $rows = [];
            foreach (DB::connection('tenant')->table('branches')->pluck('id') as $branchId) {
                foreach (self::ORDER_TYPES as $type) {
                    $rows[] = ['branch_id' => (int) $branchId, 'order_type' => $type, 'number_day' => null, 'last_no' => 0, 'created_at' => $now, 'updated_at' => $now];
                }
            }
            if ($rows !== []) {
                DB::connection('tenant')->table('order_day_counters')->insertOrIgnore($rows);
            }
        }

        $schema->table('receipt_layout_settings', function (Blueprint $table) use ($schema) {
            if (! $schema->hasColumn('receipt_layout_settings', 'show_day_no')) {
                $table->boolean('show_day_no')->default(false)->after('show_cancel_cross');
            }
        });
    }

    public function down(): void
    {
        $schema = Schema::connection('tenant');

        $schema->table('receipt_layout_settings', function (Blueprint $table) use ($schema) {
            if ($schema->hasColumn('receipt_layout_settings', 'show_day_no')) {
                $table->dropColumn('show_day_no');
            }
        });

        $schema->dropIfExists('order_day_counters');

        if ($schema->hasIndex('sales_orders', 'sales_orders_day_no_index')) {
            $schema->table('sales_orders', fn (Blueprint $table) => $table->dropIndex('sales_orders_day_no_index'));
        }
        $schema->table('sales_orders', function (Blueprint $table) use ($schema) {
            foreach (['day_no_date', 'day_no'] as $column) {
                if ($schema->hasColumn('sales_orders', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
