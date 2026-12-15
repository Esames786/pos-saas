<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ITEM-NOTE-1 — the instruction a cashier types on one item ("less spicy") gets its own Edit Layout switch.
 *
 * receipt_layout_settings.show_item_note: offered on the bill, KOT and reminder layouts. On the KOT layout it also
 * shows the "Instruction" button on the POS cart line. OFF by default: on 15 Dec 2026 no tenant had a single line
 * with an instruction, so no paper changes on deploy.
 *
 * A tiny table (a few rows per tenant); a boolean with a default is an INSTANT change on MySQL 8.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::connection('tenant')->table('receipt_layout_settings', function (Blueprint $table) {
            if (! Schema::connection('tenant')->hasColumn('receipt_layout_settings', 'show_item_note')) {
                $table->boolean('show_item_note')->default(false)->after('show_day_no');
            }
        });
    }

    public function down(): void
    {
        Schema::connection('tenant')->table('receipt_layout_settings', function (Blueprint $table) {
            if (Schema::connection('tenant')->hasColumn('receipt_layout_settings', 'show_item_note')) {
                $table->dropColumn('show_item_note');
            }
        });
    }
};
