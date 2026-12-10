<?php

namespace Tests\Feature\Edge;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * EDGE-RUNTIME-BOUNDARY-HARDEN-1 (#4/#5/#6) — proves route REGISTRATION per runtime mode by booting
 * the app AS a Branch Server (APP_ROLE forced before boot). On a Branch Server the entire Cloud SaaS
 * surface (web AND the central API) is not even registered; only the Edge runtime endpoints are —
 * and they actually answer over HTTP. Cloud-side behavior (edge.local.* absent) is asserted in
 * EdgeRuntimeBoundaryTest which boots in the default cloud mode.
 */
class EdgeBranchServerRegistrationTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('APP_ROLE=branch_server');
        $_ENV['APP_ROLE'] = 'branch_server';
        $_SERVER['APP_ROLE'] = 'branch_server';
        // A real appliance always carries its own machine-local key (config/app.php resolves app.key
        // from EDGE_LOCAL_APP_KEY on a branch_server); provide one so the fail-closed boot guard passes.
        $key = 'base64:' . base64_encode(random_bytes(32));
        putenv("EDGE_LOCAL_APP_KEY={$key}");
        $_ENV['EDGE_LOCAL_APP_KEY'] = $key;
        $_SERVER['EDGE_LOCAL_APP_KEY'] = $key;
        parent::setUp();
    }

    protected function tearDown(): void
    {
        putenv('APP_ROLE');
        unset($_ENV['APP_ROLE'], $_SERVER['APP_ROLE']);
        putenv('EDGE_LOCAL_APP_KEY');
        unset($_ENV['EDGE_LOCAL_APP_KEY'], $_SERVER['EDGE_LOCAL_APP_KEY']);
        parent::tearDown();
    }

    public function test_branch_server_registers_only_edge_runtime_routes(): void
    {
        $this->assertSame('branch_server', \App\Support\EdgeRuntime::mode());

        // Edge runtime endpoints ARE registered.
        $this->assertTrue(Route::has('edge.local.health'));
        $this->assertTrue(Route::has('edge.local.ready'));
        $this->assertTrue(Route::has('edge.local.build-info'));

        // The whole Cloud SaaS surface (web) is NOT registered.
        foreach ([
            'tenant.pos.store', 'tenant.shifts.store', 'tenant.sales-orders.split-bill.store',
            'tenant.purchase-orders.index', 'tenant.finance.accounts.index',
            'tenant.manufacturing.production-orders.store', 'central.tenants.index',
            'central.tenants.provision', 'public.home',
        ] as $name) {
            $this->assertFalse(Route::has($name), "Cloud route [$name] must NOT be registered on a Branch Server.");
        }

        // The central/API surface (edge.api.*) is NOT registered either — proves the boundary is not
        // web-only; the API group simply does not exist on a Branch Server.
        $this->assertFalse(Route::has('edge.api.pair'));
        $this->assertFalse(Route::has('edge.api.bootstrap.create'));
    }

    public function test_branch_server_edge_endpoints_answer_over_http(): void
    {
        $this->getJson('/edge/local/health')->assertOk()->assertJson(['status' => 'ok', 'runtime_mode' => 'branch_server']);
        $this->getJson('/edge/local/build-info')->assertOk()->assertJson(['product' => 'Bingoo POS Edge']);

        // EDGE-LOCAL-RUNTIME-1: before the local DB is provisioned / a bootstrap is imported, readiness
        // FAILS the local-runtime checks (503) and must never claim selling readiness.
        $this->getJson('/edge/local/ready')
            ->assertStatus(503)
            ->assertJson([
                'ready' => false,
                'local_database' => 'not_ready',
                'bootstrap_binding' => 'not_ready',
                'operational_stock' => 'not_ready',
                'activation_ready' => false,
            ]);
    }

    public function test_branch_server_route_census_is_only_the_approved_surface(): void
    {
        // EXACT census: enumerate EVERY registered route URI (not just known cloud names) so a
        // framework/fallback/unnamed route can never sneak onto a Branch Server. Any new route fails
        // this test until it is deliberately added to the approved set.
        $approved = [
            'up',                    // framework health probe (non-secret) — deliberately approved
            'edge/local/health',
            'edge/local/ready',
            'edge/local/build-info',
            // EDGE-LOCAL-AUTH-1 — local login/logout/status (Edge-credential auth; NOT POS).
            'edge/local/login',
            'edge/local/logout',
            'edge/local/status',
            // EDGE-LOCAL-POS-1 — the branch-local POS surface (edge.auth + edge.branch gated; cash
            // quick_sale/takeaway only; deliberately approved).
            'edge/local/pos/terminals',
            'edge/local/pos/terminal/select',
            'edge/local/pos/shift',
            'edge/local/pos/shift/open',
            'edge/local/pos/shift/close',
            'edge/local/pos/reminder-pause',                  // D2 (deliberately approved, 20 Oct 2026): POS-REMINDER-PAUSE-1 twin on the local shift row
            'edge/local/pos/sales',
            // EDGE-LOCAL-POS-1 restaurant layer (deliberately approved).
            'edge/local/pos/restaurant/board',
            'edge/local/pos/restaurant/tables/{table}/open',
            'edge/local/pos/restaurant/table-sessions/{session}/close',
            'edge/local/pos/held-sales',
            'edge/local/pos/held-sales/{sale}/kot',
            'edge/local/pos/held-sales/{sale}/settle',
            'edge/local/pos/held-sales/{sale}/cancel',
            'edge/local/pos/held-sales/{sale}/split',
            'edge/local/pos/manager-approvals/verify',
            // ONLINE-POS PARITY (deliberately approved): Preview Bill + table reservations.
            'edge/local/pos/preview-bill',
            'edge/local/pos/restaurant/tables/{table}/reservation',
            'edge/local/pos/restaurant/tables/{table}/reserve',
            'edge/local/pos/restaurant/tables/{table}/unreserve',
            // EDGE-CASHIER-UI-1/2 (deliberately approved): THE cashier page (tenant.pos.index + the Edge runtime since Phase 3 Stage A) + Recall reads.
            'edge/local/pos',
            'edge/local/pos/held-sales/{sale}',
            'edge/local/pos/void-reasons',
            'edge/local/pos/customers',
            'edge/local/pos/customers/quick-store',           // EDGE PHASE 4 (deliberately approved): offline add-customer (Online quick-store twin)
            'edge/local/pos/customers/{customer}/addresses',  // EDGE PHASE 4 (deliberately approved): offline add-address (Online add-address twin)
            'edge/local/pos/returns/search',      // F1 sales returns
            'edge/local/pos/returns/sales/{sale}',
            'edge/local/pos/returns',
            'edge/local/pos/returns/{return}',
            'edge/local/pos/suppliers',           // F2 supplier finance: Suppliers → Supplier Ledger → Record Payment
            'edge/local/pos/suppliers/options',
            'edge/local/pos/suppliers/{supplier}/ledger',
            'edge/local/pos/suppliers/payments',
            'edge/local/pos/finance/events/{event}',
            'edge/local/pos/finance/journal',     // F2 General Journal (supplier / AP dimension)
            'edge/local/pos/finance/journal/options',
            'edge/local/pos/purchase-returns',        // F3 purchase returns
            'edge/local/pos/purchase-returns/options',
            'edge/local/pos/purchase-returns/grns/{grn}',
            'edge/local/pos/purchase-returns/{event}',
            // EDGE-CASHIER-UI-4 (deliberately approved): printing.
            'edge/local/pos/sales/{sale}/receipt',
            'edge/local/pos/sales/{sale}/kot-reprint',
            'edge/local/pos/print-jobs',
            'edge/local/pos/print-jobs/{job}/document',
            'edge/local/pos/print-jobs/{job}/printed',
            'edge/local/pos/print-jobs/{job}/retry',
            // EDGE-CASHIER-UI-5 (deliberately approved): Quick Report on the canonical report authority.
            // P4 (deliberately approved): the ONE operator/admin health page.
            'edge/local/pos/health',
            // KHATRI OWNER CONTROL (21 Nov 2026, deliberately approved): Switch to Offline / Return to Online on the health page.
            'edge/local/pos/authority/switch-offline',
            'edge/local/pos/authority/return-online',
            // 0.9.1 K8 (deliberately approved): the Switch to Offline live status JSON polled by the health page.
            'edge/local/pos/authority/switch-status',
            // EDGE 0.9 (deliberately approved): Update now + counter self-enrolment.
            'edge/local/pos/updates/update-now',
            'edge/local/enroll',
            'edge/local/pos/quick-report/options',
            'edge/local/pos/quick-report/view',
            'edge/local/pos/quick-report/network',
            'edge/local/pos/quick-report/email',
            // Shift parity + business-friendly sync state (deliberately approved).
            'edge/local/pos/shift/summary',
            'edge/local/pos/sync/summary',
            // ═══ PARITY WORKSTREAMS (owner directive 20 Sep 2026) — one block per team, append-only, mirrors routes/edge_runtime.php ═══
            // ── W1 (Team 1) — shell / navigation ──
            'edge/local/assets/{path}', // W1: whitelisted public/assets streamer (unauthenticated; tests/Feature/Edge/EdgeLocalAssetRouteTest)
            'edge/local/storage/{path}', // W-C: whitelisted storage/app/public image streamer (unauthenticated; EdgeLocalAssetRouteTest)
            // ── W2 (Team 2) — menu & sale ──
            // ── W3 (Team 3) — tables & order lifecycle ──
            'edge/local/pos/restaurant/table-sessions',
            'edge/local/pos/restaurant/table-sessions/{session}',
            'edge/local/pos/restaurant/table-sessions/{session}/bill-preview',
            'edge/local/pos/restaurant/table-sessions/{session}/bill-requested',
            'edge/local/pos/restaurant/table-sessions/{session}/move',
            'edge/local/pos/restaurant/table-sessions/{session}/merge',
            'edge/local/pos/held-sales/{sale}/reattach-table',
            'edge/local/pos/recent-sales',
            // ── W4 (Team 4) — shifts / permissions / finance ──
            'edge/local/pos/shifts',                              // R1.8 shift history (tenant.shifts.index)
            'edge/local/pos/shifts/{shift}',                      // R1.9 shift detail (tenant.shifts.show)
            'edge/local/pos/sales-returns',                       // R3.6 returns list (tenant.sales-returns.index)
            'edge/local/pos/sales-returns/{salesReturn}',         // R3.6 return detail (tenant.sales-returns.show)
            'edge/local/pos/supplier-payments',                   // R8.4 (tenant.supplier-payments.index)
            'edge/local/pos/supplier-payments/{event}',           // R8.4 (tenant.supplier-payments.show)
            'edge/local/pos/finance/manual-journals',             // R8.6 (tenant.finance.manual-journals.index)
            'edge/local/pos/finance/manual-journals/{event}',     // R8.6 (tenant.finance.manual-journals.show)
            'edge/local/pos/purchase-return-list',                // R9.4 (tenant.purchase-returns.index)
            'edge/local/pos/purchase-return-list/{event}',        // R9.4 (tenant.purchase-returns.show)
            'edge/local/pos/quick-report/settings',               // R5.2 saved selection (tenant.pos.quick-report-send)
            'edge/local/pos/quick-report/save-settings',
            // ── W5 (Team 5) — printing ──
            'edge/local/pos/sales/{sale}/kot',
            'edge/local/pos/sales/{sale}/reminders/confirm',
            'edge/local/pos/print-jobs/{job}/reminder-reprint',
            'edge/local/pos/print-jobs/{job}/dismiss',
            'edge/local/pos/sales/{sale}/printing/retry',
            'edge/local/pos/bill-preview/document',
            'edge/local/pos/print-preferences',
            // ── W-B (next release) — the ONE shared cashier view + canonical JSON twins + the separate screens (same tenant views) ──
            'edge/local/pos/shared',            // Phase 2 alias of edge/local/pos — Stage B: a 301 redirect to it
            'edge/local/pos/server-time',
            'edge/local/pos/totals/quote',
            'edge/local/pos/promotions/quote',
            'edge/local/pos/restaurant/board/html',
            'edge/local/pos/restaurant/table-sessions/{session}/open-orders',
            'edge/local/pos/shifts/open',
            'edge/local/pos/shifts/{shift}/close',
            'edge/local/pos/shared/shifts',
            'edge/local/pos/shared/shifts/{shift}',
            'edge/local/pos/sales-returns/create',
            'edge/local/pos/shared/sales-returns',
            'edge/local/pos/shared/sales-returns/{salesReturn}',
            'edge/local/pos/held-sales/{sale}/split-bill',
        ];

        $uris = collect(\Illuminate\Support\Facades\Route::getRoutes()->getRoutes())
            ->map(fn ($r) => $r->uri())
            ->unique()
            ->values()
            ->all();

        $unexpected = array_values(array_diff($uris, $approved));
        $this->assertSame([], $unexpected, 'Unexpected routes registered on a Branch Server: ' . implode(', ', $unexpected));
    }

    public function test_branch_server_returns_404_for_unregistered_cloud_paths(): void
    {
        // Not registered -> 404 (routing), regardless of middleware. Proves no cloud surface exists.
        $this->get('/pos')->assertNotFound();
        $this->get('/login')->assertNotFound();
        $this->get('/api/edge/pair')->assertNotFound();
    }
}
