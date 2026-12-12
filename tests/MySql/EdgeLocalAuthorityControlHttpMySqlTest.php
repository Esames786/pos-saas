<?php

namespace Tests\MySql;

use App\Http\Controllers\Edge\EdgeLocalAuthorityControlController;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeHandbackOrchestrator;
use App\Services\Edge\EdgeOfflineSwitchService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * KHATRI OWNER CONTROL (21 Nov 2026) — "Switch to Offline" / "Return to Online" on the operator status page are a thin,
 * guarded surface over the EXISTING engine: explicit permission, confirm field, lock, idempotency, audit; every refusal is the
 * engine's own; no stale override reaches the engine from HTTP; the CLI mechanism is untouched.
 */
class EdgeLocalAuthorityControlHttpMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;

    private int $branchId;

    private int $userId;

    protected function setUp(): void
    {
        putenv('APP_ROLE=branch_server');
        $_ENV['APP_ROLE'] = $_SERVER['APP_ROLE'] = 'branch_server';
        $key = 'base64:' . base64_encode(random_bytes(32));
        putenv("EDGE_LOCAL_APP_KEY={$key}");
        $_ENV['EDGE_LOCAL_APP_KEY'] = $_SERVER['EDGE_LOCAL_APP_KEY'] = $key;
        parent::setUp();
        config(['database.connections.edge_local' => array_merge(config('database.connections.edge_local', []), [
            'host' => config('database.connections.tenant.host'), 'port' => config('database.connections.tenant.port'),
            'database' => config('database.connections.tenant.database'), 'username' => config('database.connections.tenant.username'), 'password' => config('database.connections.tenant.password'),
        ])]);
        DB::purge('edge_local');
        DB::setDefaultConnection('tenant');
        $this->ensureEdgeSchema();
        $this->cleanTenant(['edge_sync_outbox', 'edge_local_user_credentials', 'edge_local_print_worker_state', 'edge_local_authority_worker_state',
            'print_jobs', 'printers', 'terminals', 'branches', 'users']);
        config(['app.role' => 'branch_server', 'app.key' => config('app.key') ?: 'base64:' . base64_encode(random_bytes(32)), 'cache.default' => 'array']);
        $this->branchId = $this->makeBranch(['name' => 'Control Branch']);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'CT' . Str::random(4), 'name' => 'Control Owner']);
        $this->bindEdgeLocalMeta($this->branchId, 1, 42, 'control-device-uuid', 1);
        DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema_version'), 'authority_state' => 'standby']);
        $this->seedEdgeCredential($this->userId, $this->branchId, 1);
        config(['edge.sync.device_id' => 'control-device-uuid', 'edge.sync.device_secret' => 'x', 'edge.update.install_root' => sys_get_temp_dir() . '/edge-ctl-' . uniqid()]);
    }

    protected function tearDown(): void
    {
        putenv('APP_ROLE');
        unset($_ENV['APP_ROLE'], $_SERVER['APP_ROLE']);
        putenv('EDGE_LOCAL_APP_KEY');
        unset($_ENV['EDGE_LOCAL_APP_KEY'], $_SERVER['EDGE_LOCAL_APP_KEY']);
        parent::tearDown();
    }

    private function user(bool $withPermission): User
    {
        $user = User::on('tenant')->findOrFail($this->userId);
        if ($withPermission) {
            $perm = Permission::findOrCreate(EdgeLocalAuthorityControlController::PERMISSION, 'tenant');
            $user->givePermissionTo($perm);
        }
        app(\Spatie\Permission\PermissionRegistrar::class)->forgetCachedPermissions();

        return $user->fresh();
    }

    private function asLocal(User $user)
    {
        return $this->actingAs($user, 'tenant')->withSession(['edge_login_epoch' => 1, 'edge_credential_version' => 1]);
    }

    private function authorityState(): string
    {
        return (string) DB::connection('tenant')->table('edge_local_meta')->value('authority_state');
    }

    public function test_the_routes_are_registered_inside_the_guarded_group_with_csrf(): void
    {
        foreach (['edge.local.pos.authority.switch-offline', 'edge.local.pos.authority.return-online'] as $name) {
            $this->assertTrue(Route::has($name), $name);
            $route = Route::getRoutes()->getByName($name);
            $this->assertSame(['POST'], $route->methods());
            $raw = $route->middleware();
            $this->assertContains('edge.auth', $raw, "{$name} requires the enrolled local session");
            $this->assertContains('edge.branch', $raw, "{$name} requires the bound branch");
            $this->assertContains('throttle:6,1', $raw, "{$name} is throttled");
            // CSRF: the web group validates tokens by default; bootstrap/app.php exempts only '*/api/print-agent/*' and 'api/edge/*'
            // (installer/device calls). These browser actions are neither.
            $this->assertContains('web', $route->gatherMiddleware(), "{$name} runs in the web group");
            $this->assertStringStartsWith('edge/local/pos/authority/', $route->uri());
            $this->assertStringNotContainsString('api/', $route->uri(), "{$name} must not fall under a CSRF-exempt API path");
            $this->assertTrue(\App\Support\EdgeRouteManifest::isAllowed($name), "{$name} is on the Edge runtime route allowlist");
            // The health page (same group) and the actions share one guard set — no weaker group for the actions.
            $this->assertSame(Route::getRoutes()->getByName('edge.local.pos.health.view')->middleware(), array_values(array_diff($raw, ['throttle:6,1'])));
        }

        // 0.9.1 K8: the live switch status the page polls — GET, same guard set as the page itself, allowlisted, no API path.
        $status = Route::getRoutes()->getByName('edge.local.pos.authority.switch-status');
        $this->assertNotNull($status);
        $this->assertSame(['GET', 'HEAD'], $status->methods());
        $this->assertSame('edge/local/pos/authority/switch-status', $status->uri());
        $this->assertSame(Route::getRoutes()->getByName('edge.local.pos.health.view')->middleware(), $status->middleware());
        $this->assertTrue(\App\Support\EdgeRouteManifest::isAllowed('edge.local.pos.authority.switch-status'));
    }

    public function test_unauthenticated_and_unauthorized_requests_never_reach_the_engine(): void
    {
        $this->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes'])->assertRedirect('/edge/local/login');
        $this->post('/edge/local/pos/authority/return-online', ['confirm' => 'yes'])->assertRedirect('/edge/local/login');

        $plain = $this->user(false);
        $this->asLocal($plain)->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes'])->assertForbidden();
        $this->asLocal($plain)->post('/edge/local/pos/authority/return-online', ['confirm' => 'yes'])->assertForbidden();
        $this->assertSame('standby', $this->authorityState());

        // The page shows the two controls only to a permitted user.
        $html = $this->asLocal($plain)->get('/edge/local/pos/health');
        if ($html->getStatusCode() === 200) {
            $html->assertSee('Selling authority')->assertDontSee('id="btn-switch-offline"', false);
        }
        $html = $this->asLocal($this->user(true))->get('/edge/local/pos/health');
        if ($html->getStatusCode() === 200) {
            $html->assertSee('id="btn-switch-offline"', false)->assertSee('id="btn-return-online"', false)->assertSee('Who sells now');
        }
    }

    public function test_without_the_confirm_field_nothing_happens(): void
    {
        $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/switch-offline', []);
        $r->assertRedirect('/edge/local/pos/health');
        $this->assertFalse(session('authority_control')['ok']);
        $this->assertStringContainsString('Not confirmed', session('authority_control')['message']);
        $this->assertSame('standby', $this->authorityState());
    }

    public function test_switch_to_offline_without_the_cloud_authority_names_the_one_action_and_changes_nothing(): void
    {
        // Real services, no mocks: lease mode is not provisioned on this appliance (no Cloud authority URL) — nothing any waiting
        // could fix, so the press is refused at once with the one thing to do, and nothing is recorded.
        $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
        $r->assertRedirect('/edge/local/pos/health');
        $ctl = session('authority_control');
        $this->assertFalse($ctl['ok']);
        $this->assertSame('refused', $ctl['outcome']);
        $this->assertStringContainsString('run the Bingoo Edge setup', $ctl['message']);
        $this->assertNull($ctl['switch_id']);
        $this->assertSame('standby', $this->authorityState(), 'a refused switch never moves the authority');
        $this->assertNull(app(EdgeOfflineSwitchService::class)->pending());
    }

    public function test_return_to_online_in_standby_is_idempotent_and_the_cli_contract_is_reused_for_blockers(): void
    {
        $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/return-online', ['confirm' => 'yes']);
        $r->assertRedirect('/edge/local/pos/health');
        $this->assertTrue(session('authority_control')['ok']);
        $this->assertStringContainsString('nothing to return', session('authority_control')['message']);

        // Local writer, REAL orchestrator (same object the CLI uses): with zero acknowledged heartbeats its assessment names
        // CONNECTION_NOT_STABLE (needs 2 consecutive acks) → shown verbatim as the blocker, authority untouched, nothing bypassed.
        DB::connection('tenant')->table('edge_local_meta')->update(['authority_state' => 'local_active', 'heartbeat_consecutive_acks' => 0]);
        $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/return-online', ['confirm' => 'yes']);
        $ctl = session('authority_control');
        $this->assertIsArray($ctl, 'status ' . $r->getStatusCode());
        $this->assertFalse($ctl['ok'], $ctl['message'] ?? '');
        $this->assertStringStartsWith('Return to Online is BLOCKED: ', $ctl['message']);
        $this->assertStringContainsString('CONNECTION_NOT_STABLE', $ctl['message']);
        $this->assertSame('local_active', $this->authorityState(), 'a blocked handback never moves the authority');
    }

    public function test_switch_to_offline_records_the_request_returns_at_once_and_the_page_shows_its_live_status(): void
    {
        config(['edge.authority.heartbeat_url' => 'https://cloud.control.test/api/edge/authority/heartbeat', 'edge.authority.handback_url' => 'https://cloud.control.test/api/edge/authority/handback']);
        Http::fake();
        $owner = $this->user(true);
        // K8: the press RECORDS the switch (state file) and returns at once; the authority worker completes it. A stale override
        // smuggled into the form has nowhere to go: the record carries no override and the engine is not called from HTTP.
        $r = $this->asLocal($owner)->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes', 'accept_stale' => '1', 'reason' => 'x']);
        $r->assertRedirect('/edge/local/pos/health');
        $ctl = session('authority_control');
        $this->assertTrue($ctl['ok'], $ctl['message']);
        $this->assertSame('recorded', $ctl['outcome']);
        $this->assertNotNull($ctl['switch_id']);
        $this->assertSame('standby', $this->authorityState(), 'nothing switched inside the request');
        Http::assertNothingSent();
        $pending = app(EdgeOfflineSwitchService::class)->pending();
        $this->assertSame([$ctl['switch_id'], 'pending', 'switch'], [$pending['id'], $pending['status'], $pending['source']]);
        $this->assertStringContainsString('Control Owner', (string) $pending['requested_by'], 'identity from the session');
        $this->assertArrayNotHasKey('accept_stale', $pending);
        $this->assertArrayNotHasKey('reason', $pending);

        // A second press (or a second person) does not start a second switch.
        $this->asLocal($owner)->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
        $this->assertSame('already_pending', session('authority_control')['outcome']);

        // The small JSON the page polls: non-secret, never cached, works for any enrolled session on the branch.
        $s = $this->asLocal($this->user(false))->getJson('/edge/local/pos/authority/switch-status');
        $s->assertOk();
        $this->assertStringContainsString('no-store', (string) $s->headers->get('Cache-Control'));
        $this->assertSame(['standby', 'cloud', 'pending', true], [$s->json('state'), $s->json('selling'), $s->json('switch.status'), $s->json('switch.active')]);
        $this->assertNotEmpty($s->json('switch.message'));
        $this->assertStringNotContainsString('device_secret', $s->getContent());

        // The page renders the live status block and lets Return to Online withdraw the pending switch.
        $html = $this->asLocal($owner)->get('/edge/local/pos/health');
        $html->assertOk();
        $html->assertSee('id="switch-status"', false)->assertSee('data-active="1"', false)->assertSee('Switching to Offline…')
            ->assertSee('/edge/local/pos/authority/switch-status', false);
        $this->assertDoesNotMatchRegularExpression('/id="btn-return-online"[^>]*disabled/', $html->getContent(), 'Return to Online is enabled while a switch is pending');

        $this->asLocal($owner)->post('/edge/local/pos/authority/return-online', ['confirm' => 'yes']);
        $ctl = session('authority_control');
        $this->assertSame(['switch_cancelled', true], [$ctl['outcome'], $ctl['ok']]);
        $this->assertNull(app(EdgeOfflineSwitchService::class)->pending());
        $this->assertSame('cancelled', $this->asLocal($owner)->getJson('/edge/local/pos/authority/switch-status')->json('switch.status'));
        $this->assertSame('standby', $this->authorityState());

        // JSON clients get JSON.
        $j = $this->asLocal($owner)->postJson('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
        $j->assertOk()->assertJsonPath('outcome', 'recorded')->assertJsonPath('ok', true);
    }

    public function test_a_concurrent_click_waits_and_an_already_offline_appliance_is_idempotent(): void
    {
        $lock = Cache::lock(EdgeLocalAuthorityControlController::LOCK, 30);
        $this->assertTrue($lock->get());
        try {
            $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
            $this->assertFalse(session('authority_control')['ok']);
            $this->assertStringContainsString('already in progress', session('authority_control')['message']);
        } finally {
            $lock->release();
        }

        DB::connection('tenant')->table('edge_local_meta')->update(['authority_state' => 'local_active']);
        $r = $this->asLocal($this->user(true))->post('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
        $this->assertTrue(session('authority_control')['ok']);
        $this->assertStringContainsString('already OFFLINE', session('authority_control')['message']);
        $this->assertSame('local_active', $this->authorityState());
    }

    /**
     * 0.9.3 — Switch to Offline pressed WHILE the Branch Server repairs itself. Before, the press got the 503 repair notice and was
     * lost (the Sandbox drill needed 14 presses). Now it is KEPT in the state file (no database needed) and the page says so.
     */
    public function test_a_press_while_a_repair_runs_is_kept_and_the_notice_says_so(): void
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e093-press-' . bin2hex(random_bytes(4));
        config(['edge.state.dir' => $dir]);
        $file = new \App\Services\Edge\EdgeAuthorityStateFile($dir);
        try {
            $file->update(fn (array $s) => array_replace($s, ['heal' => ['phase' => 'schema', 'started_at' => now()->toIso8601String()]]), 'test');
            $user = $this->user(true);
            $session = ['edge_login_epoch' => 1, 'edge_credential_version' => 1, auth('tenant')->getName() => $user->id];

            // a page call / a press without the confirmation keeps nothing
            $this->actingAs($user, 'tenant')->withSession($session)->postJson('/edge/local/pos/authority/switch-offline', [])->assertStatus(503);
            $this->assertArrayNotHasKey(EdgeOfflineSwitchService::AFTER_REPAIR_KEY, $file->read());

            $r = $this->actingAs($user, 'tenant')->withSession($session)->postJson('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);
            $r->assertStatus(503)->assertJson(['repairing' => true, 'switch_pending' => true]);
            $this->assertStringContainsString('Your Switch to Offline is kept', (string) $r->json('message'));
            $note = $file->read()[EdgeOfflineSwitchService::AFTER_REPAIR_KEY] ?? null;
            $this->assertSame($user->id, (int) ($note['user_id'] ?? 0), 'the person who pressed, from the session — never from the form');
            $this->assertSame('standby', $this->authorityState(), 'nothing switches while the repair runs');

            // the HTML notice for a person says it too
            $html = $this->actingAs($user, 'tenant')->withSession($session)->get('/edge/local/pos/health');
            $html->assertStatus(503);
            $this->assertStringContainsString('Your Switch to Offline is kept', $html->getContent());
        } finally {
            @unlink($dir . DIRECTORY_SEPARATOR . 'authority.json');
            foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }
}
