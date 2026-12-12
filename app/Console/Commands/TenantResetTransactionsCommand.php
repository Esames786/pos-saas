<?php

namespace App\Console\Commands;

use App\Services\Tenancy\TenancyManager;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * TENANT-RESET-1 (Khatri #5, 2026-08-10): wipe a tenant's TRANSACTIONS while keeping every
 * piece of master data — the "demo today, start real business tomorrow" reset.
 *
 * KEEPS: products/categories/combos/modifiers/recipes, customers + address book, suppliers,
 * users/roles/permissions (including Owner email/password), branches/terminals/floors/tables/waiters, printers + routing +
 * layouts + paired agents, payment methods, delivery channels/riders, chart of accounts,
 * departments + mappings, promotions, report schedules, settings.
 *
 * WIPES (truncate, ids restart at 1): sales + payments + returns + KOTs + cancellations,
 * shifts + daily closings, GL journals, cash/bank + customer/supplier ledgers + payments,
 * expenses, opening balances, purchasing (PO/GRN/bills/returns, invoice nettings, credit moves), all stock movement +
 * balances + counts + transfers + batches, kitchen/manufacturing transactions, department
 * stock/handovers, print jobs, schedule runs. Restaurant tables reset to 'available'.
 *
 * KASHIF-CATERING-UAT-RESET-1 also wipes catering DOCUMENTS — bookings, estimates,
 * advances, refunds, final invoices, production releases, material/store issues —
 * and keeps catering CONFIGURATION: profiles, cost blocks, the Material Rate Book,
 * printer mappings, settings. Until this was added the command was not merely
 * incomplete for a catering tenant but unsafe: it truncated the journals and stock
 * ledgers those documents referenced and left the documents behind.
 *
 * Triple-guarded: --yes, --confirm=<tenant_code> must match, refuses on a Branch Server. Refuses, before deleting
 * anything, when any tenant table is not classified as wipe or keep.
 * ALWAYS take a DB backup before running this on a real tenant.
 */
class TenantResetTransactionsCommand extends Command
{
    protected $signature = 'tenant:reset-transactions {tenant_code} {--yes} {--confirm=}';

    protected $description = 'Wipe a tenant\'s transactional data (sales/finance/stock/shifts) keeping ALL master data. Guarded + destructive.';

    /** Transaction tables in FK-safe wipe order (children first; FK checks are off anyway). */
    private const WIPE_TABLES = [
        // sales + printing
        'sale_payments', 'sales_order_line_cancellations', 'kot_batch_lines', 'kot_batches',
        'sales_return_lines', 'sales_returns', 'sales_order_rider_assignments', 'sales_order_lines',
        // PLACE-LEARNING-1: the evidence goes with its orders; the learned places stay (like every delivery place).
        'delivery_place_sightings', 'sales_orders',
        // ORDER-DAY-NO-1: the per-day DI/TA/DL/QS counters go with the orders they numbered;
        // after a reset the next order of the day starts again at 1.
        'order_day_counters',
        'sales_ledgers', 'manager_approvals', 'print_jobs', 'restaurant_table_sessions',
        'print_prepares', // PRINT-PREPARE-1 (canonical 2b054814): agent-side PDF preparation cache (FK printers, cleaned daily) — transactional like print_jobs
        // OFFLINE EDGE (Cloud side): the exactly-once registry of Branch-Server sales applied into the
        // sales tables above. It belongs WITH those sales — kept alone it would make a replayed Edge
        // sale read as "already applied" and silently vanish after a reset. Absent on tenants that
        // never received an Edge sale (hasTable guard above).
        'edge_inbound_sale_ingestions',
        'edge_inbound_return_ingestions',  // F1: Edge return-event registry (transactional)
        'edge_returnable_sales',           // F1: appliance returnable-sale cache (transactional shadows)
        'edge_returnable_sale_lines',
        'edge_inbound_supplier_finance_ingestions',
        'edge_inbound_purchase_return_ingestions',
        // Ping/reboot work items handed to a print agent — transient, exactly like
        // the print jobs beside them. The paired AGENTS and printers are master
        // data and are kept; a week-old queued reboot is not.
        'print_agent_commands',
        // shifts + closings
        'cash_count_lines', 'daily_closings', 'shifts',
        // finance transactions
        'journal_lines', 'journal_entries', 'cash_bank_account_transactions',
        'customer_ledgers', 'customer_payments', 'supplier_ledgers', 'supplier_payments',
        'expense_voucher_lines', 'expense_vouchers', 'opening_balance_lines', 'opening_balance_batches',
        // VOID-PURGE-1: numbers held back from deleted entries — numbering restarts with the transactions.
        'purged_numbers',
        'department_handovers',
        // purchasing (SUPPLIER-RUNNING-ACCOUNT-1: which credit settled which bill — goes with them)
        // SUPPLIER-NET-BILL-1: a return deducted on an invoice, and a credit moved off another bill to allow it.
        // Both point at bills and returns wiped below; left behind, a new return reusing an old id would collide
        // with the netting row's unique key.
        'supplier_credit_reallocations', 'purchase_bill_return_nettings',
        // SUPPLIER-CREDIT-CLARITY-1: a payment's part moved from one invoice to another by a person — the record of
        // those moves points at the payments and bills wiped here; kept, it would be a history of invoices that are gone.
        'supplier_credit_moves',
        // PURCHASE-EDIT-1: the edit / void history of receipts and invoices wiped below — goes with them.
        'goods_receipt_revisions',
        'supplier_credit_allocations',
        'purchase_bill_lines', 'purchase_bills', 'goods_receipt_lines', 'goods_receipts',
        'purchase_return_lines', 'purchase_returns', 'purchase_order_lines', 'purchase_orders',
        // stock transactions
        'stock_ledgers', 'stock_balances', 'inventory_batches',
        'stock_adjustment_lines', 'stock_adjustments', 'stock_count_lines', 'stock_count_sessions',
        'stock_transfer_lines', 'stock_transfers', 'recipe_consumptions',
        'kitchen_production_ingredients', 'kitchen_productions', 'kitchen_wastages',
        // department stock
        'department_stock_ledgers', 'department_stock_balances',
        'department_stock_transfer_lines', 'department_stock_transfers',
        'department_count_lines', 'department_count_sessions', 'department_count_adjustments',
        'department_consumption_exceptions',
        // manufacturing transactions
        'manufacturing_consumption_lines', 'manufacturing_consumption_records',
        'manufacturing_scrap_lines', 'manufacturing_scrap_records',
        'manufacturing_rejection_lines', 'manufacturing_rejection_records',
        'finished_good_receipt_lines', 'finished_good_receipts',
        'material_requisition_lines', 'material_requisitions', 'wip_job_lines', 'wip_jobs',
        'production_orders',
        // report runs (schedule CONFIG is kept)
        'report_schedule_runs',
        // KASHIF-CATERING-UAT-RESET-1: catering business documents.
        //
        // These were unclassified until now, which made this command UNSAFE for a
        // catering tenant rather than merely incomplete: it truncates journals and
        // stock ledgers, so a reset would have left every booking, advance, refund
        // and material issue in place pointing at accounting and stock rows that
        // no longer existed. The command warned about the unclassified tables and
        // carried on.
        //
        // Ordered children-first like everything above. Catering CONFIG — profiles,
        // cost blocks, printer mappings, settings, the Material Rate Book — is
        // master data and is kept, exactly as recipes and products are.
        'catering_email_logs', 'catering_event_reminders',
        'catering_material_issue_events', 'catering_material_issue_lines', 'catering_material_issues',
        'catering_production_release_lines', 'catering_production_releases',
        'catering_refunds', 'catering_final_invoices', 'catering_advances',
        'catering_cost_snapshots', 'catering_estimate_line_cost_blocks',
        // Which managed kitchen instructions a LINE selected — transactional,
        // wiped with the lines. The vocabulary itself is master data, kept.
        'catering_estimate_line_instruction',
        'catering_estimate_lines', 'catering_estimates',
        // KASHIF-EVENT-HISTORY-1: a booking's remembered states are DOCUMENT
        // history — after a reset the events they snapshot no longer exist, so
        // keeping them would be a museum of dangling ids.
        'catering_event_revisions',
        'catering_events',
        // The record of house rates being APPLIED to documents. Wiped with the
        // documents it points at: after a reset those estimate ids no longer
        // exist, and a surviving log would read as a history of quotations
        // nobody can open. The commercial decisions themselves are not lost —
        // catering_material_commercial_rates is master data and is KEPT below,
        // so what the house charges, and every dated change to it, survives.
        'catering_commercial_rate_applications',
    ];

    /** Master-data sanity tables: their counts must be IDENTICAL before and after. */
    private const KEEP_SENTINELS = [
        'products', 'categories', 'customers', 'customer_addresses', 'users', 'suppliers',
        // printing setup must survive a reset untouched: devices, kitchen routing, per-terminal
        // bindings/auto-print and the receipt/KOT layouts.
        'printers', 'category_printer_mappings', 'terminal_printer_settings', 'receipt_layout_settings',
        // operational configuration
        'accounts', 'payment_methods', 'terminals', 'branches', 'report_schedules',
        'void_reasons', 'manager_pins', 'delivery_channels', 'delivery_riders',
        'restaurant_tables', 'restaurant_floors', 'restaurant_waiters', 'roles', 'permissions',
    ];

    public function handle(TenancyManager $tenancy): int
    {
        if (\App\Support\EdgeRuntime::isBranchServer()) {
            $this->error('Refusing: transactional reset never runs on a Branch Server.');

            return self::FAILURE;
        }

        $code = (string) $this->argument('tenant_code');
        if (! $this->option('yes') || $this->option('confirm') !== $code) {
            $this->error("Refusing: pass --yes and --confirm={$code} (typed confirmation) to reset '{$code}'. TAKE A BACKUP FIRST.");

            return self::FAILURE;
        }

        $tenant = \App\Models\Master\Tenant::where('tenant_code', $code)->first();
        if (! $tenant) {
            $this->error("Tenant '{$code}' not found.");

            return self::FAILURE;
        }

        $tenancy->activate($tenant);

        // COVERAGE AUDIT: every tenant table must be a deliberate decision — wiped, or knowingly
        // kept. A table added later (a new document, a new setting) would otherwise drift out of
        // this command silently and either survive a reset it should not, or be missed here.
        // FAIL CLOSED (22 Oct): this used to warn and carry on deleting. It now stops before the
        // first destructive statement, so an unknown table can never be half-reset.
        $unclassified = $this->unclassifiedTables();
        if ($unclassified !== []) {
            $this->error('Reset stopped before anything was deleted. These tables are not classified as wipe or keep: '
                .implode(', ', $unclassified).'. Nothing was changed; the reset must be updated for them before it can run.');

            return self::FAILURE;
        }

        $before = [];
        foreach (self::KEEP_SENTINELS as $table) {
            if (Schema::connection('tenant')->hasTable($table)) {
                $before[$table] = DB::connection('tenant')->table($table)->count();
            }
        }

        $wiped = [];
        DB::connection('tenant')->statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::WIPE_TABLES as $table) {
                if (! Schema::connection('tenant')->hasTable($table)) {
                    continue;
                }
                $count = DB::connection('tenant')->table($table)->count();
                DB::connection('tenant')->statement("TRUNCATE TABLE `{$table}`");
                if ($count > 0) {
                    $wiped[$table] = $count;
                }
            }
        } finally {
            DB::connection('tenant')->statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // operational state derived from transactions
        DB::connection('tenant')->table('restaurant_tables')->update(['status' => 'available']);

        // verify: every sentinel unchanged, every wiped table empty.
        $failures = [];
        foreach ($before as $table => $count) {
            $after = DB::connection('tenant')->table($table)->count();
            if ($after !== $count) {
                $failures[] = "{$table}: {$count} -> {$after}";
            }
        }
        foreach (array_keys($wiped) as $table) {
            if (DB::connection('tenant')->table($table)->count() !== 0) {
                $failures[] = "{$table}: not empty after truncate";
            }
        }

        $this->info("reset '{$code}': ".count($wiped).' transactional tables wiped ('.array_sum($wiped).' rows): '
            .collect($wiped)->map(fn ($n, $t) => "{$t}={$n}")->implode(', '));
        $this->info('master data kept: '.collect($before)->map(fn ($n, $t) => "{$t}={$n}")->implode(', '));

        if ($failures) {
            $this->error('INTEGRITY FAILURES: '.implode(' | ', $failures));

            return self::FAILURE;
        }
        $this->info('integrity: all master-data counts unchanged; all transaction tables empty.');

        return self::SUCCESS;
    }

    /**
     * Master/config tables that are deliberately KEPT but are not worth asserting a count on
     * (the sentinels above are the ones we prove). Anything outside these three lists is
     * refused (the reset stops before deleting) so a newly added table can never silently escape this command's contract.
     */
    private const KNOWN_KEPT = [
        'migrations', 'cache', 'cache_locks', 'sessions', 'password_reset_tokens', 'languages',
        'currencies', 'currency_denominations', 'units', 'unit_conversions',
        'product_variants', 'product_barcodes', 'product_branch_prices', 'product_translations',
        // PHARMACY-PACKS-1: how a product is packed (box / strip) — catalogue, not a transaction.
        'product_pack_units',
        'product_variant_translations', 'category_translations', 'products_translations',
        'modifier_groups', 'modifiers', 'product_modifier_group', 'combos', 'combo_components',
        'recipes', 'recipe_ingredients', 'promotions', 'promotion_targets',
        'departments', 'department_category_maps', 'department_product_overrides',
        'service_charge_settings', 'manufacturing_posting_settings',
        // SUPPLIER-RUNNING-ACCOUNT-1: the owner's choice to pay suppliers on account — configuration.
        'purchasing_settings',
        // PARTNER-SHARE-1: the agreed rate list with a partner kitchen — a price list, like the
        // department mappings above. The report computes from sales, so a reset leaves nothing stale.
        'share_partners', 'share_rates',
        'manufacturing_boms', 'manufacturing_bom_lines', 'manufacturing_customers',
        'expense_categories', 'cash_bank_accounts', 'branch_user', 'terminal_user',
        'model_has_roles', 'model_has_permissions', 'role_has_permissions',
        'user_printer_settings', 'pos_quick_report_settings', 'print_agents', 'customer_addresses', 'report_schedules',
        // Translations of master data are master data: they are kept for the
        // same reason the customer and supplier rows they name are kept. Both
        // sat unclassified — surviving a reset by accident rather than by
        // decision, which is precisely what this command's contract forbids.
        'customer_translations', 'supplier_translations',
        'edge_local_meta', 'edge_local_user_credentials',
        // P0 BRANCH AUTHORITY LEASE: who may write a branch is authority state, not a
        // transaction. Wiping it would silently un-fence the Cloud while an appliance
        // might still be the branch writer — the split brain the lease exists to prevent.
        'edge_branch_authority_leases',
        // Branch Server local tables (database/migrations/edge). They never exist on a cloud tenant, and this command
        // refuses to run on a Branch Server, so a reset has no business with them: kept, untouched. Listed so that a
        // database that once hosted the Edge schema (a test database) is not mistaken for drift by the fail-closed check.
        'edge_auth_audit', 'edge_consumed_assertions', 'edge_local_print_deliveries', 'edge_local_print_worker_state',
        'edge_operational_stock_balances', 'edge_operational_stock_baselines', 'edge_operational_stock_movements',
        // CANONICAL REHEARSAL Phase E (30 Oct 2026): the Branch Server tables the Edge branch added after canonical's list —
        // sync outbox, lease worker / connection state, baseline cutovers, local backups + update records, table reservations,
        // the F2/F3 supplier-finance and purchase-return projections + their local events — same class, same reason: appliance
        // state that never exists on a cloud tenant; this command refuses to run on a Branch Server.
        'edge_sync_outbox', 'edge_local_authority_worker_state', 'edge_local_connection_transitions', 'edge_baseline_cutovers',
        'edge_local_backups', 'edge_local_updates', 'edge_local_table_reservations',
        'edge_local_supplier_finance_events', 'edge_local_supplier_finance_effects', 'edge_supplier_finance_applied_events',
        'edge_supplier_finance_suppliers', 'edge_supplier_finance_bills', 'edge_supplier_finance_accounts',
        'edge_supplier_finance_cash_bank_accounts', 'edge_supplier_finance_ledger_entries',
        'edge_local_purchase_return_events', 'edge_local_purchase_return_lines', 'edge_purchase_return_applied_events',
        'edge_purchase_return_grns', 'edge_purchase_return_grn_lines',
        // EDGE 0.9 CONTINUITY (stream A): the appliance's read-only mirror of the Cloud's open shifts / table orders / held bills
        // and the adoption register — Branch Server state, same class and reason as above (never on a cloud tenant; this
        // command refuses to run on a Branch Server).
        'edge_mirror_meta', 'edge_mirror_shifts', 'edge_mirror_table_sessions', 'edge_mirror_table_orders',
        'edge_mirror_order_lines', 'edge_mirror_held_sales', 'edge_mirror_adoptions',
        // EDGE 0.9.1 SELF-HEAL (W1): the heartbeat loop's one-row write probe — Branch Server state, same class and reason.
        'edge_local_health_probe',
        // EDGE PHASE 4 (offline add-customer): the appliance's customer_uuid → Cloud customer map is customer IDENTITY, kept
        // with the customers it names (a reset wipes transactions, never who the customers are).
        'customer_uuid_aliases',
        // Catering CONFIGURATION, kept for the same reason recipes are: it
        // describes how the business quotes and costs, not what it has sold.
        // The Material Rate Book in particular is a caterer's price list — losing
        // it to a transaction reset would be losing master data.
        'catering_product_profiles', 'catering_product_cost_blocks',
        'catering_material_rates', 'catering_printer_mappings', 'catering_settings',
        // The house's own sittings (Sehri, Iftar, Walima…) — configuration the
        // owner tuned, not a transaction. A reset must never retime them.
        'catering_service_time_presets',
        // What materials are CHARGED at — a price list, like the cost book
        // beside it. Losing it to a transaction reset would be losing master
        // data, and every linked dish would forget what the house rate was.
        'catering_material_commercial_rates',
        // VOID-PURGE-1: the Owner's record of permanently deleted entries — an audit trail, kept across a reset.
        'purged_entries',
        // The managed kitchen-instruction vocabulary — how the kitchen is told
        // things, not what was sold. Master data, kept.
        'catering_instructions',
        // ONLINE-ORDERING-1: the ordering website's setup — hours, which terminal rings,
        // delivery areas and fees, deal add-ons. Configuration, not sales: kept.
        'web_settings', 'web_order_routes', 'delivery_zones', 'combo_modifier_group',
        // Societies inside the areas, the branch's map point and the distance fee bands — setup too.
        'delivery_zone_places', 'web_branch_settings', 'delivery_fee_bands',
    ];

    /** Tenant tables this command has no opinion about — any one of them stops the reset before it deletes. */
    private function unclassifiedTables(): array
    {
        $all = array_map(
            fn ($row) => array_values((array) $row)[0],
            DB::connection('tenant')->select('SHOW TABLES')
        );
        $classified = array_merge(self::WIPE_TABLES, self::KEEP_SENTINELS, self::KNOWN_KEPT);

        return array_values(array_diff($all, $classified));
    }
}
