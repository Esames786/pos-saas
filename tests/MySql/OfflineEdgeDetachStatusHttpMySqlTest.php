<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\OfflineEdgeController;
use App\Models\Tenant\User;
use App\Services\Tenancy\TenantProvisioner;
use App\Support\Pos\PosPermissionCatalog;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\MySql\Support\EdgeSetupCloudFixture;

/**
 * EDGE 0.9.1 (W7, contract K2) — Settings → Offline Edge over the REAL tenant HTTP stack:
 *   - one plain-language Branch Server line per paired branch: Healthy / Sick: reason / Repairing itself / Silent since … /
 *     Detached by … at … / Unknown (old Branch Server version) / Not heard from yet (+ "Selling offline now" while it holds);
 *   - Detach / Re-attach: OWNER-ONLY (the buttons render only with the permission; the routes answer 403 without it),
 *     a typed DETACH while it is selling offline, audited ([edge-setup-audit]); Re-attach warns when it has been silent;
 *   - only the Owner role is ever granted the two permissions (the Cashier (Counter) template and the catalogue groups never).
 */
class OfflineEdgeDetachStatusHttpMySqlTest extends MySqlTenantTestCase
{
    use EdgeSetupCloudFixture;

    public const TENANT_CODE = 'e10detach';

    private const TZ = 'Asia/Karachi'; // the Owner's default branch (fixture) — the page's display time zone

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ValidateCsrfToken::class, VerifyCsrfToken::class]);
        $this->seedEdgeCloud(['tenant.offline-edge.index']);
        DB::connection('tenant')->table('edge_branch_authority_leases')->delete();
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 16, 0, 'UTC'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            $this->cleanupEdgeCloud();
        } catch (\Throwable $e) {
        }
        parent::tearDown();
    }

    private function asUser(string $user): static
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->actingAs(User::on('tenant')->find($this->users[$user]), 'tenant');
    }

    private function page(string $user = 'owner'): \Illuminate\Testing\TestResponse
    {
        return $this->asUser($user)->get($this->tenantUrl('/settings/offline-edge'))->assertOk();
    }

    /** The Cloud lease of branch A as the heartbeat writes it (defaults: a live, healthy-beating standby). */
    private function lease(array $attrs): void
    {
        $c = DB::connection('tenant');
        $row = $attrs + [
            'branch_id' => $this->branchA, 'device_public_uuid' => 'device-a', 'holder' => 'cloud', 'edge_state' => 'standby',
            'heartbeat_seq' => 5, 'lease_ttl_seconds' => 120, 'last_heartbeat_at' => now(), 'expires_at' => now()->addSeconds(120),
            'fenced_at' => null, 'released_at' => null, 'release_reason' => null,
            'edge_health' => null, 'edge_health_reason' => null, 'edge_health_at' => null,
            'detached_at' => null, 'detached_by_user_id' => null, 'detach_reason' => null,
            'created_at' => now(), 'updated_at' => now(),
        ];
        $c->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->delete();
        $c->table('edge_branch_authority_leases')->insert($row);
    }

    private function statusOf(\Illuminate\Testing\TestResponse $page): array
    {
        $html = (string) $page->getContent();
        $this->assertSame(1, preg_match('/<div class="mt-1 edge-server-status" data-state="([a-z]+)">.*?edge-server-status-text">([^<]*)<\/span>/s', $html, $m), 'the status line is rendered');

        return ['state' => $m[1], 'text' => html_entity_decode(trim($m[2]), ENT_QUOTES)];
    }

    private function local(Carbon $at): string
    {
        return $at->copy()->setTimezone(self::TZ)->format('j M, g:i A');
    }

    public function test_the_status_line_reads_in_plain_words_for_every_state(): void
    {
        // Not paired → no line at all.
        $this->assertStringNotContainsString('edge-server-status', (string) $this->page()->getContent());
        $this->makeDevice($this->branchA, 'status-secret');

        $this->assertSame(['state' => 'waiting', 'text' => 'Not heard from yet'], $this->statusOf($this->page()));

        $this->lease([]); // beating, no health block (a 0.9.0 Branch Server)
        $this->assertSame(['state' => 'unknown', 'text' => 'Unknown (old Branch Server version)'], $this->statusOf($this->page()));

        $this->lease(['edge_health' => 'ok', 'edge_health_at' => now()]);
        $this->assertSame(['state' => 'healthy', 'text' => 'Healthy'], $this->statusOf($this->page()));

        $this->lease(['edge_health' => 'sick', 'edge_health_reason' => 'local database problem', 'edge_health_at' => now()]);
        $page = $this->page();
        $this->assertSame(['state' => 'sick', 'text' => 'Sick: local database problem'], $this->statusOf($page));
        $page->assertSee('The Online POS keeps selling.');

        $this->lease(['edge_health' => 'sick', 'edge_health_reason' => null, 'edge_health_at' => now()]);
        $this->assertSame('Sick: its database has a problem', $this->statusOf($this->page())['text']);

        $this->lease(['edge_health' => 'healing', 'edge_health_reason' => 'rebuilding', 'edge_health_at' => now()]);
        $this->assertSame(['state' => 'repairing', 'text' => 'Repairing itself'], $this->statusOf($this->page()));

        // A Branch Server that stopped sending health while still beating (downgraded) reads Unknown, never a stale Healthy.
        $this->lease(['edge_health' => 'ok', 'edge_health_at' => now()->subMinutes(10)]);
        $this->assertSame('unknown', $this->statusOf($this->page())['state']);

        $last = now()->subMinutes(3);
        $this->lease(['edge_health' => 'ok', 'edge_health_at' => $last, 'last_heartbeat_at' => $last, 'expires_at' => $last->copy()->addSeconds(120)]);
        $this->assertSame(['state' => 'silent', 'text' => 'Silent since ' . $this->local($last) . ' (no message for more than 2 minutes)'], $this->statusOf($this->page()));

        $this->lease(['holder' => 'edge', 'edge_state' => 'local_active', 'fenced_at' => now(), 'edge_health' => 'ok', 'edge_health_at' => now()]);
        $page = $this->page();
        $this->assertSame('healthy', $this->statusOf($page)['state']);
        $page->assertSee('Selling offline now');

        $this->lease(['detached_at' => now()->subMinutes(30), 'detached_by_user_id' => $this->users['owner'], 'detach_reason' => 'PC sent for repair', 'edge_health' => 'ok', 'edge_health_at' => now()]);
        $page = $this->page();
        $this->assertSame(['state' => 'detached', 'text' => 'Detached by Owner at ' . $this->local(now()->subMinutes(30))], $this->statusOf($page));
        $page->assertSee('PC sent for repair')->assertSee('never waits for this Branch Server');
    }

    public function test_detach_and_reattach_are_owner_only_buttons_and_routes(): void
    {
        $this->makeDevice($this->branchA, 'owner-only-secret');
        $this->lease(['edge_health' => 'ok', 'edge_health_at' => now()]);
        $this->grantTo('manager', ['tenant.offline-edge.index', 'tenant.offline-edge.security', 'tenant.offline-edge.auto-takeover']);
        $detachUrl = $this->tenantUrl('/settings/offline-edge/branches/' . $this->branchA . '/detach');
        $reattachUrl = $this->tenantUrl('/settings/offline-edge/branches/' . $this->branchA . '/reattach');

        // Without the permission: no button, and the route refuses (even a manager with every other Offline Edge control).
        $this->assertStringNotContainsString('edge-detach-form', (string) $this->page('owner')->getContent(), 'the route permission is not granted yet');
        $this->assertStringNotContainsString('edge-detach-form', (string) $this->page('manager')->getContent());
        $this->asUser('manager')->post($detachUrl)->assertStatus(403);
        $this->asUser('manager')->post($reattachUrl)->assertStatus(403);
        $this->asUser('cashier')->post($detachUrl)->assertStatus(403);
        $this->assertNull(DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->value('detached_at'));

        // The Owner (the provisioner grants these two to the Owner role only).
        $this->grantTo('owner', [OfflineEdgeController::DETACH_PERMISSION, OfflineEdgeController::REATTACH_PERMISSION]);
        $page = $this->page('owner');
        $page->assertSee('edge-detach-form', false)->assertDontSee('edge-reattach-form', false)->assertDontSee('edge-detach-typed', false);

        Log::spy();
        $this->asUser('owner')->post($detachUrl, ['reason' => 'PC broken'])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'Alpha Branch is detached') && str_contains($s, 'Press Re-attach'));
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === '[edge-setup-audit] edge.branch.detached'
            && $c['user_id'] === $this->users['owner'] && $c['branch_id'] === $this->branchA && $c['reason'] === 'PC broken' && $c['was_selling_offline'] === false)->once();
        $row = DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->first();
        $this->assertNotNull($row->detached_at);
        $this->assertSame($this->users['owner'], (int) $row->detached_by_user_id);
        $this->assertSame('PC broken', $row->detach_reason);

        $page = $this->page('owner');
        $this->assertSame('detached', $this->statusOf($page)['state']);
        $page->assertSee('edge-reattach-form', false)->assertDontSee('edge-detach-form', false)->assertDontSee('edge-reattach-warning', false);
        $this->asUser('owner')->post($detachUrl)->assertRedirect()->assertSessionHasErrors('detach');
        $this->asUser('manager')->post($reattachUrl)->assertStatus(403);

        // Re-attach while it is beating: no warning; audited; the line goes back to Healthy.
        Log::spy();
        $this->asUser('owner')->post($reattachUrl)->assertRedirect()->assertSessionHasNoErrors()->assertSessionMissing('warning')
            ->assertSessionHas('status', 'Alpha Branch is re-attached to its Branch Server.');
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === '[edge-setup-audit] edge.branch.reattached'
            && $c['user_id'] === $this->users['owner'] && $c['warned'] === false)->once();
        $this->assertSame('healthy', $this->statusOf($this->page('owner'))['state']);
        $this->asUser('owner')->post($reattachUrl)->assertRedirect()->assertSessionHasErrors('detach');
    }

    public function test_detach_while_selling_offline_needs_the_typed_word_and_reattach_warns_when_silent(): void
    {
        $this->makeDevice($this->branchA, 'typed-secret');
        $this->grantTo('owner', [OfflineEdgeController::DETACH_PERMISSION, OfflineEdgeController::REATTACH_PERMISSION]);
        $this->lease(['holder' => 'edge', 'edge_state' => 'local_active', 'fenced_at' => now(), 'edge_health' => 'sick', 'edge_health_reason' => 'local database problem', 'edge_health_at' => now()]);
        $detachUrl = $this->tenantUrl('/settings/offline-edge/branches/' . $this->branchA . '/detach');

        $page = $this->page('owner');
        $page->assertSee('edge-detach-typed', false)->assertSee('Its offline sales will still reach the Cloud.')->assertSee('name="confirm_text"', false);

        // No / wrong word → refused, nothing changes.
        $this->asUser('owner')->post($detachUrl, ['reason' => 'x'])->assertRedirect()->assertSessionHasErrors('detach');
        $this->asUser('owner')->post($detachUrl, ['confirm_text' => 'yes'])->assertRedirect()->assertSessionHasErrors('detach');
        $this->assertNull(DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->value('detached_at'));

        // The word (any case, spaces trimmed) → detached; the Online POS sells again; the message says the sales still come.
        Log::spy();
        $this->asUser('owner')->post($detachUrl, ['confirm_text' => ' detach '])->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('status', fn ($s) => str_contains($s, 'offline sales on the Branch Server will still reach the Cloud'));
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === '[edge-setup-audit] edge.branch.detached' && $c['was_selling_offline'] === true && $c['typed_confirmation'] === true)->once();
        $row = DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->first();
        $this->assertSame('cloud', $row->holder);
        $this->assertNotNull($row->detached_at);

        // Five minutes of silence, then Re-attach: done, with a plain warning (never refused).
        $this->travel(5)->minutes();
        $silentSince = $this->local(Carbon::create(2026, 12, 10, 12, 16, 0, 'UTC'));
        $page = $this->page('owner');
        $page->assertSee('edge-reattach-warning', false)->assertSee('has been silent since ' . $silentSince);
        $this->asUser('owner')->post($this->tenantUrl('/settings/offline-edge/branches/' . $this->branchA . '/reattach'))
            ->assertRedirect()->assertSessionHasNoErrors()
            ->assertSessionHas('warning', fn ($w) => str_contains($w, 'has been silent since ' . $silentSince) && str_contains($w, 'The Online POS keeps selling'));
        $page = $this->page('owner');
        $this->assertSame('silent', $this->statusOf($page)['state']);
        $page->assertSee('edge-flash-warning', false);
    }

    public function test_only_the_owner_role_is_ever_granted_detach_and_reattach(): void
    {
        foreach (OfflineEdgeController::OWNER_ONLY_PERMISSIONS as $permission) {
            $this->assertNotContains($permission, PosPermissionCatalog::cashier());
            $this->assertNotContains($permission, PosPermissionCatalog::manager());
            $this->assertNotContains($permission, PosPermissionCatalog::finance());
        }
        // A NEW tenant's Cashier (Counter) template, built by the real provisioner, lacks them.
        DB::setDefaultConnection('tenant');
        try {
            app(PermissionRegistrar::class)->forgetCachedPermissions();
            Role::where('name', PosPermissionCatalog::CASHIER_ROLE_TEMPLATE)->where('guard_name', 'tenant')->delete();
            $cashier = app(TenantProvisioner::class)->provisionCashierRoleTemplate(true);
            $this->assertNotNull($cashier);
            foreach (OfflineEdgeController::OWNER_ONLY_PERMISSIONS as $permission) {
                $this->assertFalse($cashier->permissions->pluck('name')->contains($permission), "{$permission} leaked into the cashier template");
            }
        } finally {
            DB::setDefaultConnection(config('tenancy.master_connection', 'master'));
        }
    }
}
