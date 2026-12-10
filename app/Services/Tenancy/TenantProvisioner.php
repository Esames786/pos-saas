<?php

namespace App\Services\Tenancy;

use App\Models\Master\Plan;
use App\Models\Master\Subscription;
use App\Models\Master\Tenant;
use App\Models\Master\TenantDatabase;
use App\Models\Master\TenantDomain;
use App\Models\Tenant\Branch;
use App\Models\Tenant\Currency;
use App\Models\Tenant\User;
use App\Support\Pos\PosPermissionCatalog;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Throwable;

class TenantProvisioner
{
    public function __construct(
        protected TenancyManager $tenancyManager
    ) {}

    /**
     * @param bool $passwordIsHashed TRIAL-SIGNUP-QUEUE-1: the queued trial signup hashes the password in the
     *        request and hands the worker only the hash — the queue payload sits in the `jobs` table.
     */
    public function provisionTenant(Tenant $tenant, string $ownerPassword, bool $passwordIsHashed = false): Tenant
    {
        // Provisioning (117 migrations + base seed) takes longer than PHP-FPM's
        // max_execution_time (30s) — the request was being killed mid-provision,
        // leaving migration_status stuck at "running". Lift the PHP limit and
        // keep going even if the admin navigates away; the whole method is
        // idempotent (updateOrCreate / IF NOT EXISTS / migrate --force), so a
        // re-click also safely completes a half-done provision.
        @set_time_limit(0);
        ignore_user_abort(true);

        $dbName = $this->makeDatabaseName($tenant);

        // PROD-FIX: read creds from config, NOT env() — under `config:cache`
        // runtime env() returns null, which used to store db_username='root'
        // (the fallback) and break every later tenant connection with
        // "Access denied for 'root'@'localhost'". config/database.php reads
        // the TENANT_DB_* env vars at cache-build time, so this is cache-safe.
        $template = config('database.connections.tenant');

        TenantDatabase::updateOrCreate(
            ['tenant_id' => $tenant->id],
            [
                'db_connection' => 'tenant',
                'db_host'       => $template['host'] ?? '127.0.0.1',
                'db_port'       => $template['port'] ?? 3306,
                'db_database'   => $dbName,
                'db_username'   => $template['username'] ?? 'root',
                'db_password'   => $template['password'] ?? null,
                'migration_status' => 'pending',
            ]
        );

        DB::connection('master')->statement(
            "CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
        );

        $tenant->refresh()->load('database');

        try {
            $tenant->database->update(['migration_status' => 'running']);

            $this->tenancyManager->activate($tenant);

            Artisan::call('migrate', [
                '--database' => 'tenant',
                '--path'     => 'database/migrations/tenant',
                '--force'    => true,
            ]);

            $this->seedTenantBaseData($tenant, $ownerPassword, $passwordIsHashed);

            $tenant->database->update(['migration_status' => 'completed']);

            $tenant->update([
                'status'       => 'active',
                'activated_at' => $tenant->activated_at ?: now(),
            ]);

            TenantDomain::where('tenant_id', $tenant->id)
                ->where('is_primary', true)
                ->update(['status' => 'active']);

            $this->tenancyManager->deactivate();

            // PROD-FIX: the spatie permission cache is ONE shared key for both
            // master and tenant permission tables. Provisioning rebuilds it with
            // TENANT perms, which 403s the central superadmin panel afterwards.
            // Flush as the LAST step so the next request rebuilds it correctly.
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

            return $tenant->fresh(['domains', 'database', 'subscription']);
        } catch (Throwable $e) {
            if ($tenant->database) {
                $tenant->database->update(['migration_status' => 'failed']);
            }

            $this->tenancyManager->deactivate();
            app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

            throw $e;
        }
    }

    public function provisionDemoTenant(): Tenant
    {
        // BUG-056 FIX: use a single canonical trial expiry date applied to BOTH
        // the tenant row and the subscription row so the middleware gate and the
        // UI banner always agree on when the trial expires.
        $trialEndsAt = now()->addMonths(2);

        $tenant = Tenant::firstOrCreate(
            ['tenant_code' => 'demo'],
            [
                'business_name' => 'Demo Store',
                'owner_name'    => 'Demo Owner',
                'owner_email'   => 'owner@demo.com',
                'currency_code' => 'PKR',
                'status'        => 'active',
                'trial_ends_at' => $trialEndsAt,
                'activated_at'  => now(),
            ]
        );

        TenantDomain::updateOrCreate(
            ['domain' => 'demo.' . config('tenancy.tenant_base_domain')],
            [
                'tenant_id'  => $tenant->id,
                'is_primary' => true,
                'status'     => 'active',
            ]
        );

        $plan = Plan::where('code', 'standard')->first();

        if ($plan) {
            Subscription::updateOrCreate(
                ['tenant_id' => $tenant->id],
                [
                    'plan_id'       => $plan->id,
                    'status'        => 'trial',
                    'trial_ends_at' => $trialEndsAt,  // same value as tenant row
                ]
            );
        }

        // Always drop and recreate the demo DB so provision-demo is idempotent
        $dbName = $this->makeDatabaseName($tenant);
        DB::connection('master')->statement("DROP DATABASE IF EXISTS `{$dbName}`");

        return $this->provisionTenant($tenant, 'password');
    }

    protected function seedTenantBaseData(Tenant $tenant, string $ownerPassword, bool $passwordIsHashed = false): void
    {
        DB::connection('tenant')->table('languages')->updateOrInsert(
            ['code' => 'en'],
            ['name' => 'English', 'is_rtl' => false, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]
        );

        DB::connection('tenant')->table('languages')->updateOrInsert(
            ['code' => 'ar'],
            ['name' => 'Arabic', 'is_rtl' => true, 'is_active' => false, 'created_at' => now(), 'updated_at' => now()]
        );

        $currency = Currency::updateOrCreate(
            ['code' => $tenant->currency_code ?: 'PKR'],
            [
                'name'           => $tenant->currency_code === 'PKR' ? 'Pakistani Rupee' : $tenant->currency_code,
                'symbol'         => $tenant->currency_code === 'PKR' ? 'Rs' : $tenant->currency_code,
                'decimal_places' => 2,
                'is_default'     => true,
                'is_active'      => true,
            ]
        );

        foreach ([5000, 1000, 500, 100, 50, 20, 10, 5, 2, 1] as $value) {
            $currency->denominations()->updateOrCreate(
                ['denomination_value' => $value],
                [
                    'denomination_type' => $value >= 10 ? 'note' : 'coin',
                    'is_active'         => true,
                ]
            );
        }

        // Keyed on EXISTENCE, never on the name: a tenant that renames its branch (Khatri →
        // "Khatri Biryani") used to get a SECOND "Main Branch" created on the next provision run.
        $branch = Branch::orderBy('id')->first() ?: Branch::create([
            'name'          => 'Main Branch',
            'code'          => 'MAIN',
            'business_type' => 'hybrid',
            'address'       => 'Main Branch Address',
            'phone'         => null,
            'email'         => null,
            // WEBSITE-I18N-GEO-1 P3: the business's timezone from signup (a Saudi shop runs on Asia/Riyadh);
            // every tenant from before has none and keeps Asia/Karachi.
            'timezone'      => $tenant->timezone ?: 'Asia/Karachi',
            'status'        => 'active',
        ]);

        $owner = User::updateOrCreate(
            ['email' => $tenant->owner_email ?: 'owner@' . $tenant->tenant_code . '.local'],
            [
                'name'     => $tenant->owner_name ?: 'Owner',
                'password' => $passwordIsHashed ? $ownerPassword : Hash::make($ownerPassword),
                'status'   => 'active',
                'locale'   => 'en',
            ]
        );

        $owner->branches()->syncWithoutDetaching([$branch->id]);

        $floor = \App\Models\Tenant\RestaurantFloor::firstOrCreate(
            ['branch_id' => $branch->id, 'name' => 'Ground Floor'],
            ['sort_order' => 1, 'status' => 'active']
        );

        foreach (['T1', 'T2', 'T3', 'T4', 'T5', 'T6'] as $tableNo) {
            \App\Models\Tenant\RestaurantTable::firstOrCreate(
                ['branch_id' => $branch->id, 'restaurant_floor_id' => $floor->id, 'table_no' => $tableNo],
                ['capacity' => 4, 'status' => 'available', 'sort_order' => 0]
            );
        }

        \App\Models\Tenant\RestaurantWaiter::firstOrCreate(
            ['branch_id' => $branch->id, 'code' => 'W-001'],
            ['name' => 'Default Waiter', 'status' => 'active']
        );

        // Default print layouts (KOT / Receipt / Reminder) so a new tenant can preview,
        // edit, and print all three document types out of the box — including the Reminder
        // layout — without any manual database insertion. Layouts are templates only (no
        // physical printer is seeded; the tenant maps their own hardware).
        $layoutDefaults = [
            'paper_size' => '80mm', 'show_logo' => false, 'show_branch_name' => true,
            'show_branch_address' => false, 'show_branch_phone' => false, 'show_tax_number' => false,
            'show_cashier_name' => true, 'show_customer_name' => false, 'show_table_info' => true,
            'show_bingoo_branding' => false,
            'show_order_no' => true, 'show_order_time' => true, 'show_updated_time' => true,
            'show_print_time' => true, 'show_item_codes' => false, 'show_payment_breakdown' => false,
            'font_size' => 12, 'kot_font_size' => 14, 'is_active' => true,
        ];
        $layoutTexts = [
            'kot'      => ['header_text' => '*** KITCHEN ORDER TICKET ***', 'footer_text' => null],
            // customer name + phone print on the bill by default (delivery/counter need the number)
            'receipt'  => ['header_text' => $tenant->name ?: 'Receipt', 'footer_text' => 'Thank you!', 'show_payment_breakdown' => true, 'show_bingoo_branding' => true, 'show_customer_name' => true],
            'reminder' => ['header_text' => '*** ORDER REMINDER ***', 'footer_text' => null],
        ];
        foreach ($layoutTexts as $docType => $texts) {
            DB::connection('tenant')->table('receipt_layout_settings')->updateOrInsert(
                ['branch_id' => $branch->id, 'document_type' => $docType],
                array_merge($layoutDefaults, $texts, ['created_at' => now(), 'updated_at' => now()])
            );
        }

        // Cancelling a KOT-sent item ALWAYS needs a reason, so a tenant must never start with an
        // empty list (Khatri hit exactly that on go-live day and could not cancel anything).
        foreach ([
            ['Customer changed mind', 'cancel'],
            ['Wrong item punched', 'void'],
            ['Item out of stock', 'void'],
            ['Kitchen delay', 'cancel'],
            ['Duplicate order', 'cancel'],
            ['Order cancelled by customer', 'cancel'],
        ] as $index => [$name, $type]) {
            DB::connection('tenant')->table('void_reasons')->updateOrInsert(
                ['name' => $name],
                ['reason_type' => $type, 'requires_manager_approval' => false, 'is_active' => true,
                 'created_at' => now(), 'updated_at' => now()]
            );
        }

        $tenantPermissions = [
            'tenant.dashboard',

            // Synthetic (routeless) permissions. These cannot arrive the way
            // every other name here does: deploy.sh and TenantOpsService build
            // the Owner's grant from `route_catalogs`, which only holds real
            // routes. A tenant's roles are also created AFTER its migrations
            // run, so the grant inside those migrations finds no Owner to give
            // it to. This list is the only path a new tenant has.
            'tenant.catering.advances.overpay',
            'tenant.catering.refunds.beyond-credit',
            'tenant.catering.estimates.edit-after-release',

            'tenant.users.index',
            'tenant.users.create',
            'tenant.users.store',
            'tenant.users.show',
            'tenant.users.edit',
            'tenant.users.update',
            'tenant.users.reset-password',
            'tenant.users.activate',
            'tenant.users.destroy',

            'tenant.roles.index',
            'tenant.roles.create',
            'tenant.roles.store',
            'tenant.roles.edit',
            'tenant.roles.update',
            'tenant.roles.destroy',
            'tenant.roles.permissions.edit',
            'tenant.roles.permissions.update',
            'tenant.permissions.sync',

            'tenant.branches.index',
            'tenant.branches.create',
            'tenant.branches.store',
            'tenant.branches.edit',
            'tenant.branches.update',
            'tenant.branches.destroy',
            'tenant.branches.local-mode.request',
            'tenant.branches.local-mode.cancel',

            'tenant.terminals.index',
            'tenant.terminals.create',
            'tenant.terminals.store',
            'tenant.terminals.edit',
            'tenant.terminals.update',
            'tenant.terminals.destroy',

            'tenant.currencies.index',
            'tenant.currencies.store',
            'tenant.currencies.default',
            'tenant.currency-denominations.store',
            'tenant.currency-denominations.destroy',

            'tenant.shifts.index',
            'tenant.shifts.create',
            'tenant.shifts.store',
            'tenant.shifts.show',
            'tenant.shifts.close-form',
            'tenant.shifts.close',

            'tenant.daily-closings.index',
            'tenant.daily-closings.create',
            'tenant.daily-closings.store',
            'tenant.daily-closings.show',
            'tenant.daily-closings.approve',

            'tenant.units.index',
            'tenant.units.create',
            'tenant.units.store',
            'tenant.units.edit',
            'tenant.units.update',
            'tenant.units.destroy',

            'tenant.categories.index',
            'tenant.categories.create',
            'tenant.categories.store',
            'tenant.categories.edit',
            'tenant.categories.update',
            'tenant.categories.destroy',

            'tenant.products.index',
            'tenant.products.create',
            'tenant.products.store',
            'tenant.products.show',
            'tenant.products.edit',
            'tenant.products.update',
            'tenant.products.destroy',
            'tenant.products.modifier-groups.update',

            'tenant.modifier-groups.index',
            'tenant.modifier-groups.create',
            'tenant.modifier-groups.store',
            'tenant.modifier-groups.edit',
            'tenant.modifier-groups.update',
            'tenant.modifier-groups.destroy',

            'tenant.product-variants.store',
            'tenant.product-variants.update',
            'tenant.product-variants.destroy',

            'tenant.product-barcodes.store',
            'tenant.product-barcodes.generate',
            'tenant.product-barcodes.destroy',

            'tenant.product-branch-prices.update',

            'tenant.products.bulk-import.create',
            'tenant.products.bulk-import.store',

            'tenant.inventory.index',
            'tenant.inventory.movements',
            'tenant.inventory.batches',
            'tenant.inventory.low-stock',
            'tenant.inventory.expiry-alerts',

            'tenant.stock-adjustments.index',
            'tenant.stock-adjustments.create',
            'tenant.stock-adjustments.store',
            'tenant.stock-adjustments.show',

            'tenant.stock-transfers.index',
            'tenant.stock-transfers.create',
            'tenant.stock-transfers.store',
            'tenant.stock-transfers.show',

            'tenant.stock-counts.index',
            'tenant.stock-counts.create',
            'tenant.stock-counts.store',
            'tenant.stock-counts.show',
            'tenant.stock-counts.lines.store',
            'tenant.stock-counts.lines.update',
            'tenant.stock-counts.lines.destroy',
            'tenant.stock-counts.post',
            'tenant.stock-counts.cancel',

            'tenant.departments.index',
            'tenant.departments.dashboard',
            'tenant.departments.create',
            'tenant.departments.store',
            'tenant.departments.show',
            'tenant.departments.edit',
            'tenant.departments.update',
            'tenant.departments.destroy',

            'tenant.department-stock.index',
            'tenant.department-stock.transfers.index',
            'tenant.department-stock.transfers.create',
            'tenant.department-stock.transfers.store',
            'tenant.department-stock.transfers.show',
            'tenant.department-stock.transfers.edit',
            'tenant.department-stock.transfers.update',
            'tenant.department-stock.transfers.post',
            'tenant.department-stock.transfers.cancel',

            'tenant.department-counts.index',
            'tenant.department-counts.create',
            'tenant.department-counts.store',
            'tenant.department-counts.show',
            'tenant.department-counts.edit',
            'tenant.department-counts.update',
            'tenant.department-counts.submit',
            'tenant.department-counts.approve',
            'tenant.department-counts.reject',
            'tenant.department-counts.cancel',

            'tenant.purchase-returns.index',
            'tenant.purchase-returns.create',
            'tenant.purchase-returns.store',
            'tenant.purchase-returns.show',
            'tenant.purchase-returns.edit',
            'tenant.purchase-returns.update',
            'tenant.purchase-returns.post',
            'tenant.purchase-returns.cancel',

            'tenant.suppliers.index',
            'tenant.suppliers.create',
            'tenant.suppliers.store',
            'tenant.suppliers.show',
            'tenant.suppliers.edit',
            'tenant.suppliers.update',
            'tenant.suppliers.destroy',
            'tenant.suppliers.ledger',

            'tenant.purchase-orders.index',
            'tenant.purchase-orders.create',
            'tenant.purchase-orders.store',
            'tenant.purchase-orders.show',
            'tenant.purchase-orders.approve',
            'tenant.purchase-orders.cancel',

            'tenant.goods-receipts.index',
            'tenant.goods-receipts.create',
            'tenant.goods-receipts.store',
            'tenant.goods-receipts.show',

            'tenant.purchase-bills.index',
            'tenant.purchase-bills.create',
            'tenant.purchase-bills.store',
            'tenant.purchase-bills.show',
            'tenant.purchase-bills.move-credit',

            'tenant.supplier-payments.index',
            'tenant.supplier-payments.create',
            'tenant.supplier-payments.store',
            'tenant.supplier-payments.show',
            'tenant.supplier-payments.void',

            // Customers
            'tenant.customers.index',
            'tenant.customers.create',
            'tenant.customers.store',
            'tenant.customers.show',
            'tenant.customers.edit',
            'tenant.customers.update',
            'tenant.customers.destroy',
            'tenant.customers.ledger',

            // Payment Methods
            'tenant.payment-methods.index',
            'tenant.payment-methods.store',
            'tenant.payment-methods.update',
            'tenant.payment-methods.destroy',

            // Delivery controls
            'tenant.delivery-channels.index',
            'tenant.delivery-channels.store',
            'tenant.delivery-channels.update',
            'tenant.delivery-channels.destroy',
            'tenant.delivery-riders.index',
            'tenant.delivery-riders.store',
            'tenant.delivery-riders.update',
            'tenant.delivery-riders.destroy',
            // ONLINE-ORDERING-1 — website settings + delivery areas (plan module se khulte hain).
            'tenant.online-ordering.settings.edit',
            'tenant.online-ordering.settings.update',
            'tenant.online-ordering.areas.index',
            'tenant.online-ordering.areas.update',
            'tenant.online-ordering.places.index',
            'tenant.online-ordering.places.store',
            'tenant.online-ordering.places.update',
            'tenant.online-ordering.places.destroy',
            'tenant.online-ordering.menu.index',

            // POS
            'tenant.pos.index',
            'tenant.pos.store',
            'tenant.pos.customers.quick-store',
            'tenant.pos.void-kot-item',

            // Sales Orders
            'tenant.sales-orders.index',
            'tenant.sales-orders.create',
            'tenant.sales-orders.store',
            'tenant.sales-orders.show',
            'tenant.sales-orders.cancel',

            // Sales Ledger
            'tenant.sales-ledger.index',

            // Sales Returns
            'tenant.sales-returns.index',
            'tenant.sales-returns.create',
            'tenant.sales-returns.store',
            'tenant.sales-returns.show',

            // Restaurant Floors
            'tenant.restaurant.floors.index',
            'tenant.restaurant.floors.store',
            'tenant.restaurant.floors.update',
            'tenant.restaurant.floors.destroy',

            // Restaurant Tables
            'tenant.restaurant.tables.index',
            'tenant.restaurant.tables.store',
            'tenant.restaurant.tables.update',
            'tenant.restaurant.tables.destroy',

            // Restaurant Waiters
            'tenant.restaurant.waiters.index',
            'tenant.restaurant.waiters.store',
            'tenant.restaurant.waiters.update',
            'tenant.restaurant.waiters.destroy',

            // Restaurant Board & Sessions
            'tenant.restaurant.board',
            'tenant.restaurant.table-sessions.open',
            'tenant.restaurant.table-sessions.bill-requested',
            'tenant.restaurant.table-sessions.close',
            'tenant.restaurant.table-sessions.show',

            // Held Sales
            'tenant.held-sales.index',
            'tenant.held-sales.create',
            'tenant.held-sales.store',
            'tenant.held-sales.cancel',

            // Split Bill
            'tenant.sales-orders.split-bill',
            'tenant.sales-orders.split-bill.store',

            // Table Session Extra
            'tenant.restaurant.table-sessions.bill-preview',
            'tenant.restaurant.table-sessions.move',
            'tenant.restaurant.table-sessions.merge',

            // Unit Conversions
            'tenant.unit-conversions.index',
            'tenant.unit-conversions.store',
            'tenant.unit-conversions.update',
            'tenant.unit-conversions.destroy',

            // Recipes / BOM
            'tenant.recipes.index',
            'tenant.recipes.create',
            'tenant.recipes.store',
            'tenant.recipes.show',
            'tenant.recipes.edit',
            'tenant.recipes.update',
            'tenant.recipes.destroy',

            // Kitchen Productions
            'tenant.kitchen.productions.index',
            'tenant.kitchen.productions.create',
            'tenant.kitchen.productions.store',
            'tenant.kitchen.productions.show',
            'tenant.kitchen.productions.complete',

            // Kitchen Wastages
            'tenant.kitchen.wastages.index',
            'tenant.kitchen.wastages.create',
            'tenant.kitchen.wastages.store',
            'tenant.kitchen.wastages.show',

            // Printing — Printers
            'tenant.printing.printers.index',
            'tenant.printing.printers.store',
            'tenant.printing.printers.update',
            'tenant.printing.printers.destroy',
            'tenant.printing.terminal-settings.save',

            // Printing — Category Mappings
            'tenant.printing.category-mappings.index',
            'tenant.printing.category-mappings.store',
            'tenant.printing.category-mappings.destroy',

            // Printing — Layouts
            'tenant.printing.layouts.index',
            'tenant.printing.layouts.store',
            'tenant.printing.layouts.preview',

            // Printing — Jobs
            'tenant.printing.jobs.index',
            'tenant.printing.jobs.queue-receipt',
            'tenant.printing.jobs.queue-kot',
            'tenant.printing.jobs.mark-printed',
            'tenant.printing.jobs.retry',

            // Printing — Documents
            'tenant.printing.documents.preview',

            // Printing — Print Agents
            'tenant.print-agents.index',
            'tenant.print-agents.store',
            'tenant.print-agents.regenerate-token',
            'tenant.print-agents.deactivate',
            'tenant.print-agents.pairing-code',
            'tenant.print-agents.test-print',
            'tenant.print-agents.download-windows',

            // OFFLINE-EDGE-ENTITLEMENT-1 — Offline Branch Edge settings + installer download.
            // Owner receives these; access is still gated by the offline_edge module
            // entitlement + EDGE_FEATURE_ENABLED at request time.
            'tenant.offline-edge.index',
            'tenant.offline-edge.download',
            // BRANCH-DEVICE-PAIRING-1 (+HARDEN-1) — pairing-code lifecycle + device revocation
            // + the always-reachable security-management view. Owner-only; generation
            // additionally requires entitlement + rollout at request time, while the security
            // view + cancel + revoke work regardless (security controls).
            'tenant.offline-edge.pairing-code.generate',
            'tenant.offline-edge.pairing-code.cancel',
            'tenant.offline-edge.devices.revoke',
            'tenant.offline-edge.security',
            // EDGE 0.9 — wizard setup code, device update controls, counter setup, auto-takeover setting, self-service counter.
            'tenant.offline-edge.setup-code.generate',
            'tenant.offline-edge.setup-code.cancel',
            'tenant.offline-edge.devices.update-now',
            'tenant.offline-edge.devices.maintenance-window',
            'tenant.offline-edge.counter-setup',
            'tenant.offline-edge.phone',
            'tenant.offline-edge.branch.ca',
            'tenant.offline-edge.auto-takeover',
            'tenant.offline-edge.counter-install',
            // EDGE 0.9.1 (K2) — Detach / Re-attach a branch's Branch Server. OWNER ONLY: this list feeds the Owner role alone
            // (the Cashier (Counter) template is PosPermissionCatalog::cashier(), which deliberately does not carry them).
            'tenant.offline-edge.detach',
            'tenant.offline-edge.reattach',
            // EDGE 0.9.1 (W8) — the branch's Branch Server "Alert email" field. OWNER ONLY, like Detach.
            'tenant.offline-edge.alert-email',

            // Sales Controls — Promotions
            'tenant.promotions.index',
            'tenant.promotions.create',
            'tenant.promotions.store',
            'tenant.promotions.edit',
            'tenant.promotions.update',
            'tenant.promotions.destroy',

            // Sales Controls — Service Charge
            'tenant.combos.index',
            'tenant.combos.create',
            'tenant.combos.store',
            'tenant.combos.edit',
            'tenant.combos.update',
            'tenant.combos.destroy',
            'tenant.service-charge-settings.index',
            'tenant.service-charge-settings.store',

            // Sales Controls — Void Reasons
            'tenant.void-reasons.index',
            'tenant.void-reasons.create',
            'tenant.void-reasons.store',
            'tenant.void-reasons.edit',
            'tenant.void-reasons.update',
            'tenant.void-reasons.destroy',

            // Manager Approvals
            'tenant.api.manager-approvals.verify',
            'tenant.api.pos.promotions.quote',
            'tenant.api.pos.totals.quote',
            'tenant.api.pos.table-sessions.open-orders',
            'tenant.api.catalog.barcode.lookup',

            'tenant.kitchen-display.index',
            'tenant.api.kitchen-display.orders',
            'tenant.api.kitchen-display.lines.status',
            'tenant.api.kitchen-display.orders.status',

            // Billing portal
            'tenant.billing.index',
            'tenant.billing.invoices.show',
            'tenant.billing.invoices.payments.store',
            'tenant.billing.invoices.payments.proof',

            // Plan upgrade requests
            'tenant.billing.upgrade.create',
            'tenant.billing.upgrade.store',
            'tenant.billing.upgrade.show',
            'tenant.billing.upgrade.cancel',

            // Manager PIN
            'tenant.users.manager-pin',
            'tenant.users.manager-pin.store',

            // Reports — Phase 1
            'tenant.reports.sales.summary',
            'tenant.reports.sales.items',
            'tenant.reports.sales.payments',
            'tenant.reports.sales.channels',
            'tenant.reports.sales.riders',
            'tenant.reports.shifts',
            'tenant.reports.inventory.valuation',

            // Reports — Phase 2
            'tenant.reports.daily-closings',
            'tenant.reports.inventory.movements',
            'tenant.reports.inventory.low-stock',
            'tenant.reports.inventory.expiry',
            'tenant.reports.inventory.negative-stock',
            'tenant.reports.purchases.summary',
            'tenant.reports.purchases.suppliers',
            'tenant.reports.purchases.payables',
            'tenant.reports.restaurant.tables',
            'tenant.reports.restaurant.waiters',
            'tenant.reports.restaurant.order-types',
            'tenant.reports.kitchen.recipe-consumption',
            'tenant.reports.kitchen.wastage',
            'tenant.reports.kitchen.production',
            'tenant.reports.departments.sales',
            'tenant.reports.departments.consumption',
            'tenant.reports.departments.stock',
            'tenant.reports.departments.movements',
            'tenant.reports.departments.allocation',
            'tenant.reports.departments.consumption-exceptions',
            'tenant.reports.departments.reconciliation',
            'tenant.reports.purchases.returns',
            'tenant.department-consumption-exceptions.resolve',
            'tenant.department-consumption-exceptions.ignore',
            'tenant.reports.audit.manager-approvals',
            'tenant.reports.printing.jobs',

            // Finance — Chart of Accounts (FIN-2)
            'tenant.finance.accounts.index',
            'tenant.finance.accounts.create',
            'tenant.finance.accounts.store',
            'tenant.finance.accounts.edit',
            'tenant.finance.accounts.update',
            'tenant.finance.accounts.destroy',

            // Finance — Cash & Bank Accounts (FIN-3)
            'tenant.finance.cash-bank-accounts.index',
            'tenant.finance.cash-bank-accounts.create',
            'tenant.finance.cash-bank-accounts.store',
            'tenant.finance.cash-bank-accounts.edit',
            'tenant.finance.cash-bank-accounts.update',
            'tenant.finance.cash-bank-accounts.destroy',

            // Finance — Expense Categories (FIN-4)
            'tenant.finance.expense-categories.index',
            'tenant.finance.expense-categories.create',
            'tenant.finance.expense-categories.store',
            'tenant.finance.expense-categories.edit',
            'tenant.finance.expense-categories.update',
            'tenant.finance.expense-categories.destroy',

            // Finance — Expense Vouchers (FIN-4)
            'tenant.finance.expenses.index',
            'tenant.finance.expenses.create',
            'tenant.finance.expenses.store',
            'tenant.finance.expenses.show',
            'tenant.finance.expenses.edit',
            'tenant.finance.expenses.update',
            'tenant.finance.expenses.destroy',
            'tenant.finance.expenses.post',
            'tenant.finance.expenses.void',

            // Finance — Customer Payments + Receivables (FIN-6)
            'tenant.finance.customer-payments.index',
            'tenant.finance.customer-payments.create',
            'tenant.finance.customer-payments.store',
            'tenant.finance.customer-payments.show',
            'tenant.reports.sales.receivables',

            // Finance — General Ledger (FIN-7)
            'tenant.finance.journal-entries.index',
            'tenant.finance.journal-entries.show',

            // Finance — Manual Journal Entries
            'tenant.finance.manual-journals.index',
            'tenant.finance.manual-journals.create',
            'tenant.finance.manual-journals.store',
            'tenant.finance.manual-journals.show',
            'tenant.finance.manual-journals.reverse',

            // Finance — Opening Balances / Owner Capital (FIN-13)
            'tenant.finance.opening-balances.index',
            'tenant.finance.opening-balances.create',
            'tenant.finance.opening-balances.store',
            'tenant.finance.opening-balances.show',
            'tenant.finance.opening-balances.edit',
            'tenant.finance.opening-balances.update',
            'tenant.finance.opening-balances.post',
            'tenant.finance.opening-balances.void',

            'tenant.finance.general-ledger.index',
            'tenant.finance.trial-balance.index',

            // Finance — Profit & Loss (FIN-9)
            'tenant.finance.profit-loss.index',

            // Finance — Branch-wise P&L (FIN-11)
            'tenant.finance.branch-profit-loss.index',

            // Finance — Balance Sheet (FIN-10)
            'tenant.finance.balance-sheet.index',

            // Finance — Accounting Export (FIN-12)
            'tenant.finance.export.index',

            // Coming Soon ERP extensions (ERP-SOON-1) — read-only roadmap pages.
            'tenant.finance.bank-reconciliation.index',
            'tenant.quotations.index',
            'tenant.purchase-requisitions.index',
            'tenant.purchase-returns.index',
            // Manufacturing Products (PRODUCT-CONTEXT-SPLIT-1) — manufacturing context view
            'tenant.manufacturing.products.index',
            'tenant.manufacturing.products.create',
            'tenant.manufacturing.products.store',
            'tenant.manufacturing.products.edit',
            'tenant.manufacturing.products.update',
            // Manufacturing Customers CRUD (MANUF-1)
            'tenant.manufacturing.customers.index',
            'tenant.manufacturing.customers.create',
            'tenant.manufacturing.customers.store',
            'tenant.manufacturing.customers.show',
            'tenant.manufacturing.customers.edit',
            'tenant.manufacturing.customers.update',
            'tenant.manufacturing.customers.destroy',
            // BOM CRUD (MANUF-3)
            'tenant.manufacturing.bom.index',
            'tenant.manufacturing.bom.create',
            'tenant.manufacturing.bom.store',
            'tenant.manufacturing.bom.show',
            'tenant.manufacturing.bom.edit',
            'tenant.manufacturing.bom.update',
            'tenant.manufacturing.bom.destroy',
            // Material Requisition / MRC CRUD (MANUF-4)
            'tenant.manufacturing.material-requisitions.index',
            'tenant.manufacturing.material-requisitions.create',
            'tenant.manufacturing.material-requisitions.store',
            'tenant.manufacturing.material-requisitions.show',
            'tenant.manufacturing.material-requisitions.edit',
            'tenant.manufacturing.material-requisitions.update',
            'tenant.manufacturing.material-requisitions.destroy',
            // Production Orders CRUD (MANUF-2)
            'tenant.manufacturing.production-orders.index',
            'tenant.manufacturing.production-orders.create',
            'tenant.manufacturing.production-orders.store',
            'tenant.manufacturing.production-orders.show',
            'tenant.manufacturing.production-orders.edit',
            'tenant.manufacturing.production-orders.update',
            'tenant.manufacturing.production-orders.destroy',
            // WIP job tracking CRUD (MANUF-5)
            'tenant.manufacturing.wip.index',
            'tenant.manufacturing.wip.create',
            'tenant.manufacturing.wip.store',
            'tenant.manufacturing.wip.show',
            'tenant.manufacturing.wip.edit',
            'tenant.manufacturing.wip.update',
            'tenant.manufacturing.wip.destroy',
            // Finished Goods CRUD (MANUF-6)
            'tenant.manufacturing.finished-goods.index',
            'tenant.manufacturing.finished-goods.create',
            'tenant.manufacturing.finished-goods.store',
            'tenant.manufacturing.finished-goods.show',
            'tenant.manufacturing.finished-goods.edit',
            'tenant.manufacturing.finished-goods.update',
            'tenant.manufacturing.finished-goods.destroy',
            // Scrap / Hard Waste CRUD (MANUF-7)
            'tenant.manufacturing.scrap.index',
            'tenant.manufacturing.scrap.create',
            'tenant.manufacturing.scrap.store',
            'tenant.manufacturing.scrap.show',
            'tenant.manufacturing.scrap.edit',
            'tenant.manufacturing.scrap.update',
            'tenant.manufacturing.scrap.destroy',
            // Rejections CRUD (MANUF-8)
            'tenant.manufacturing.rejections.index',
            'tenant.manufacturing.rejections.create',
            'tenant.manufacturing.rejections.store',
            'tenant.manufacturing.rejections.show',
            'tenant.manufacturing.rejections.edit',
            'tenant.manufacturing.rejections.update',
            'tenant.manufacturing.rejections.destroy',
            // Consumption CRUD (MANUF-9)
            'tenant.manufacturing.consumption.index',
            'tenant.manufacturing.consumption.create',
            'tenant.manufacturing.consumption.store',
            'tenant.manufacturing.consumption.show',
            'tenant.manufacturing.consumption.edit',
            'tenant.manufacturing.consumption.update',
            'tenant.manufacturing.consumption.destroy',
            // MFG-FIN-C — consumption posting
            'tenant.manufacturing.consumption.post',
            'tenant.manufacturing.consumption.reverse',
            // MFG-FIN-E — FG receipt posting + WIP closing
            'tenant.manufacturing.finished-goods.post',
            'tenant.manufacturing.finished-goods.reverse',
            'tenant.manufacturing.wip.close',
            // Production Reports — read-only (MANUF-10)
            'tenant.manufacturing.reports.index',
            'tenant.manufacturing.reports.export',
            // Posting Settings — configuration only, NO posting (MFG-FIN-A)
            'tenant.manufacturing.posting-settings.show',
            'tenant.manufacturing.posting-settings.edit',
            'tenant.manufacturing.posting-settings.update',
        ];

        \App\Models\Tenant\Customer::updateOrCreate(
            ['code' => 'WALK-IN'],
            [
                'name'   => 'Walk-in Customer',
                'status' => 'active',
            ]
        );

        \App\Models\Tenant\PaymentMethod::updateOrCreate(
            ['code' => 'CASH'],
            ['name' => 'Cash', 'method_type' => 'cash', 'is_cash_drawer' => true, 'is_active' => true]
        );

        \App\Models\Tenant\PaymentMethod::updateOrCreate(
            ['code' => 'CARD'],
            ['name' => 'Card', 'method_type' => 'card', 'requires_reference' => true, 'is_active' => true]
        );

        \App\Models\Tenant\PaymentMethod::updateOrCreate(
            ['code' => 'BANK'],
            ['name' => 'Bank Transfer', 'method_type' => 'bank_transfer', 'requires_reference' => true, 'is_active' => true]
        );

        \App\Models\Tenant\Supplier::updateOrCreate(
            ['code' => 'SUP-001'],
            [
                'name'                => 'Default Supplier',
                'contact_person'      => null,
                'phone'               => null,
                'email'               => null,
                'address'             => null,
                'tax_number'          => null,
                'payment_terms_days'  => 0,
                'opening_balance'     => 0,
                'current_balance'     => 0,
                'status'              => 'active',
            ]
        );

        // Report Center sections are synthetic too, and their migrations grant them to roles that
        // exist when they run — which, on a new tenant, is none. A tenant provisioned by trial signup
        // (10-07) had an Owner holding ZERO sections, so its Report Center showed nothing. Built from
        // SECTIONS so a section added later (PARTNER-SHARE-1) cannot be left out of this list.
        $tenantPermissions = array_values(array_unique(array_merge($tenantPermissions, array_map(
            [\App\Http\Controllers\Tenant\Reports\SalesReportCenterController::class, 'sectionPermission'],
            \App\Http\Controllers\Tenant\Reports\SalesReportCenterController::SECTIONS
        ))));

        foreach ($tenantPermissions as $permission) {
            Permission::findOrCreate($permission, 'tenant');
        }

        // W-E (A6): a tenant is NEW when it has no Owner role yet — decided BEFORE the Owner is created below.
        $isNewTenant = ! Role::where('name', 'Owner')->where('guard_name', 'tenant')->exists();

        $role = Role::findOrCreate('Owner', 'tenant');
        // givePermissionTo, NOT syncPermissions: on a re-provision of an existing tenant,
        // sync REPLACES the whole set and silently strips permissions granted after first
        // provision (deploy.sh grants every route-catalog permission to Owner — newer ones
        // like tenant.reports.center.* were wiped by onboarding re-runs; found on prod 2026-08-09).
        $role->givePermissionTo($tenantPermissions);

        // Every route permission deploy.sh and Master's "Sync" give the Owner (route_catalogs).
        // Without it a tenant built between two deploys — a trial signup, or a demo after its
        // nightly reset — lacked every screen newer than the list above (Report Center, Close
        // Branch, Cash Book…) until the next deploy: pharmacydemo's Owner was 180 short on 19 Oct.
        // The plan's modules still decide what actually opens.
        $catalog = DB::connection('master')->table('route_catalogs')
            ->where('route_name', 'like', 'tenant.%')->pluck('route_name')->all();
        if ($catalog) {
            $existing = Permission::where('guard_name', 'tenant')->pluck('name')->all();
            foreach (array_diff($catalog, $existing) as $permission) {
                Permission::create(['name' => $permission, 'guard_name' => 'tenant']);
            }
            $role->givePermissionTo($catalog);
        }
        $owner->syncRoles([$role]);

        // W-E (A6): the `Cashier (Counter)` role template, alongside Owner, for NEW tenants only (never assigned).
        $this->provisionCashierRoleTemplate($isNewTenant);

        // Seed the default Chart of Accounts (FIN-2). Idempotent; tenant DB is active here.
        (new \Database\Seeders\Tenant\DefaultChartOfAccountsSeeder())->run();

        // Seed default Cash & Bank accounts (FIN-3) — must run after the CoA seeder
        // (links to CoA codes 1110/1120/1210/1500).
        (new \Database\Seeders\Tenant\DefaultCashBankAccountsSeeder())->run();

        // Seed default expense categories (FIN-4) — must run after the CoA seeder
        // (links to expense CoA codes 6100-6800).
        (new \Database\Seeders\Tenant\DefaultExpenseCategoriesSeeder())->run();

        // Map payment methods → cash/bank accounts (FIN-7B) — after cash/bank seeder.
        (new \Database\Seeders\Tenant\DefaultPaymentMethodCashBankMappingSeeder())->run();
    }

    /**
     * W-E (owner decision A6) — the `Cashier (Counter)` role template = PosPermissionCatalog::cashier() (every
     * permission the POS cashier workflows check, Online and Edge alike).
     *
     * NEW tenants only: a re-provision of an existing tenant (Owner already present) creates nothing; an existing
     * role of the same name is never touched (no overwrite of a tenant-customised role, no silent expansion); the
     * role is never assigned to anyone — the tenant assigns it. Catalogue names that only arrive later through the
     * route catalog (e.g. tenant.held-sales.reattach-table) are created here so the grant cannot fail.
     * Existing tenants are reported by `permissions:audit-cashier-roles` (read-only), never granted.
     */
    public function provisionCashierRoleTemplate(bool $isNewTenant): ?Role
    {
        if (! $isNewTenant) {
            return null;
        }
        $name = PosPermissionCatalog::CASHIER_ROLE_TEMPLATE;
        if (Role::where('name', $name)->where('guard_name', 'tenant')->exists()) {
            return null;
        }

        $permissions = PosPermissionCatalog::cashier();
        foreach ($permissions as $permission) {
            Permission::findOrCreate($permission, 'tenant');
        }
        $cashier = Role::create(['name' => $name, 'guard_name' => 'tenant']);
        $cashier->givePermissionTo($permissions);

        return $cashier;
    }

    protected function makeDatabaseName(Tenant $tenant): string
    {
        $safeCode = Str::of($tenant->tenant_code)
            ->lower()
            ->replaceMatches('/[^a-z0-9_]/', '_')
            ->trim('_');

        return 'pos_tenant_' . $safeCode;
    }
}
