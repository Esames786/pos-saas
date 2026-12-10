<?php

namespace Tests\MySql\Support;

use App\Exceptions\EdgeDetachedException;
use App\Exceptions\EdgeStaleHeartbeatException;
use App\Models\Master\EdgeDevice;
use App\Models\Tenant\Branch;
use App\Services\Edge\BranchOperatingModeService;
use App\Services\Edge\EdgeAuthorityLeaseService;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\EdgeBranchContext;
use App\Services\Edge\EdgeLocalDbHealthProbe;
use App\Services\Edge\EdgeLocalDbReadiness;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * 0.9.1 SELF-HEAL test harness — Cloud lease + appliance in ONE process on the tenant test DB (the EdgeAutoTakeoverMySqlTest model):
 *
 *   Cloud     = the REAL EdgeAuthorityLeaseService (lease row, seq rules, holder, handback, K1 health, K2 detach) behind an Http::fake
 *               on the heartbeat / handback URLs, answering like EdgeAuthorityApiController; `online` false = the shop's Internet is
 *               down; detachOnCloud() = the Owner's Detach (acks then say `detached: true`, local_active gets 409 EDGE_DETACHED);
 *   Appliance = the REAL EdgeAuthorityService / EdgeHeartbeatLoop / EdgeOfflineSwitchService / EdgeAuthorityTick on the same DB,
 *               with `edge_local` pointed at it so the 2 s connect probe and the write probe hit a real MySQL;
 *   Clock     = Carbon::setTestNow (both sides read it).
 *
 * Every captured heartbeat body is kept in $beats (seq, edge_state, build?, health?).
 */
trait EdgeSelfHealHarness
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;

    protected string $shDevice;
    protected string $shTenantCode = 'edgeselfheal';
    protected int $shTenantId;
    protected int $branchId;
    protected int $userId;
    protected int $productId;
    protected bool $online = true;
    protected string $stockWatermark = 'sw:cloud-1';
    /** @var list<array> */
    protected array $beats = [];
    /** @var list<array> */
    protected array $handbacks = [];

    protected const SH_HEARTBEAT_URL = 'https://cloud.selfheal.test/api/edge/authority/heartbeat';
    protected const SH_HANDBACK_URL = 'https://cloud.selfheal.test/api/edge/authority/handback';

    protected function setUpSelfHeal(): void
    {
        DB::setDefaultConnection('tenant');
        $this->ensureEdgeSchema();
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->cleanTenant(['edge_branch_authority_leases', 'edge_local_connection_transitions', 'edge_operational_stock_movements', 'edge_operational_stock_balances',
            'edge_operational_stock_baselines', 'edge_local_user_credentials', 'edge_local_health_probe', 'edge_sync_outbox', 'edge_local_meta', 'products', 'categories', 'terminals', 'branches', 'users']);
        config(['app.role' => 'branch_server']);
        Carbon::setTestNow(Carbon::now()->startOfSecond());
        EdgeLocalDbReadiness::fakeProbe(null);
        EdgeLocalDbHealthProbe::fakeWriteProbe(null);

        $this->shDevice = 'selfheal-device-' . Str::random(8);
        $this->branchId = $this->makeBranch(['name' => 'Self-heal Branch']);
        $this->userId = $this->makeUser(['default_branch_id' => $this->branchId, 'employee_code' => 'SH' . Str::random(4), 'name' => 'Switch Owner']);
        $this->makeTerminal($this->branchId);
        $this->productId = $this->makeProduct($this->makeCategory(), ['inventory_consumption_method' => 'stock_item', 'is_stock_tracked' => 1]);

        $m = DB::connection('master');
        $m->table('tenants')->where('tenant_code', $this->shTenantCode)->delete();
        $this->shTenantId = $m->table('tenants')->insertGetId(['tenant_code' => $this->shTenantCode, 'business_name' => 'Self Heal', 'owner_name' => 'Owner', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        $m->table('edge_devices')->insert([
            'public_uuid' => $this->shDevice, 'tenant_id' => $this->shTenantId, 'branch_id' => $this->branchId, 'installation_uuid' => (string) Str::uuid(),
            'device_name' => 'selfheal-box', 'device_secret_hash' => hash('sha256', 'device-secret'), 'status' => 'active', 'active_slot' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $this->bindEdgeLocalMeta($this->branchId, 1, $this->shTenantId, $this->shDevice);
        DB::connection('tenant')->table('edge_local_meta')->update(['bootstrap_schema' => config('edge.bootstrap_schema'), 'config_schema_version' => config('edge.config_schema'), 'authority_state' => 'standby']);
        $this->acceptTestBaseline([['product_id' => $this->productId, 'product_variant_id' => null, 'quantity' => 10]]);
        DB::connection('tenant')->table('edge_operational_stock_baselines')->where('status', 'accepted')->update(['stock_watermark' => 'sw:cloud-1', 'cloud_as_of' => now()]);
        $this->seedEdgeCredential($this->userId, $this->branchId, 1);

        // edge_local = this very database (the appliance's own MySQL), so the probes hit a real server.
        $tenant = config('database.connections.tenant');
        config(['database.connections.edge_local' => array_merge(config('database.connections.edge_local', []), [
            'host' => $tenant['host'], 'port' => $tenant['port'], 'database' => $tenant['database'], 'username' => $tenant['username'], 'password' => $tenant['password'] ?? '',
        ])]);
        DB::purge('edge_local');

        config([
            'edge.authority.heartbeat_url' => self::SH_HEARTBEAT_URL,
            'edge.authority.handback_url' => self::SH_HANDBACK_URL,
            'edge.sync.device_id' => $this->shDevice,
            'edge.sync.device_secret' => 'device-secret',
            'edge.authority.ttl_seconds' => 60,
            'edge.authority.skew_margin_seconds' => 30,
            'edge.authority.interval_seconds' => 20,
            'edge.authority.auto_takeover_allowed' => false,
            'cache.default' => 'array',
        ]);
        app()->forgetInstance(EdgeBranchContext::class);

        Http::fake([
            self::SH_HEARTBEAT_URL => fn (HttpRequest $request) => $this->cloudHeartbeat($request),
            self::SH_HANDBACK_URL => fn (HttpRequest $request) => $this->cloudHandback($request),
        ]);
    }

    protected function tearDownSelfHeal(): void
    {
        Carbon::setTestNow();
        EdgeLocalDbReadiness::fakeProbe(null);
        EdgeLocalDbHealthProbe::fakeWriteProbe(null);
        try {
            $m = DB::connection('master');
            $m->table('edge_devices')->where('public_uuid', $this->shDevice)->delete();
            $m->table('tenants')->where('tenant_code', $this->shTenantCode)->delete();
        } catch (\Throwable) {
        }
        $this->resetRuntimeRole();
    }

    private function cloudDevice(): EdgeDevice
    {
        return EdgeDevice::where('public_uuid', $this->shDevice)->firstOrFail();
    }

    private function cloudHeartbeat(HttpRequest $request)
    {
        $body = $request->data();
        $this->beats[] = $body;
        if (! $this->online) {
            return Http::failedConnection('the shop internet is down');
        }
        // The real 0.9.1 Cloud (EdgeAuthorityApiController): the K1 health block normalized and stored on the lease, the K2
        // detach answered on every ack, and a detached device's local_active refused with 409 EDGE_DETACHED (+ facts).
        $health = is_array($body['health'] ?? null) ? EdgeAuthorityLeaseService::normalizeHealth($body['health']) : null;
        try {
            $view = $this->asCloudDb(fn () => app(EdgeAuthorityLeaseService::class)->heartbeat($this->cloudDevice(), (int) $body['seq'], (string) $body['edge_state'], $health));
        } catch (EdgeStaleHeartbeatException $e) {
            return Http::response(['status' => 'refused', 'failure_code' => 'STALE_HEARTBEAT', 'seq' => $e->cloudSeq], 409);
        } catch (EdgeDetachedException $e) {
            return Http::response(['status' => 'refused', 'failure_code' => $e->getMessage()] + $e->facts, 409);
        } catch (\RuntimeException $e) {
            return Http::response(['status' => 'refused', 'failure_code' => $e->getMessage()], 409);
        }

        return Http::response(['status' => 'ok', 'cloud_config_revision' => 1, 'stock_watermark' => $this->stockWatermark] + $view);
    }

    /** The Owner presses Detach on the Cloud (the real K2 service: release + mark; typed confirmation given). */
    protected function detachOnCloud(string $reason = 'owner chose Online-only'): void
    {
        $this->asCloudDb(fn () => app(EdgeAuthorityLeaseService::class)->detach($this->branchId, $this->shDevice, $this->userId, $reason, true));
    }

    /** The Cloud's database is never the appliance's: while the appliance's MySQL is "down" the Cloud still answers. */
    private function asCloudDb(callable $fn): mixed
    {
        $role = config('app.role');
        $port = (string) config('database.connections.tenant.port');
        $broken = $this->realDbPort !== null && $port !== $this->realDbPort;
        config(['app.role' => 'cloud']);
        if ($broken) {
            config(['database.connections.tenant.port' => $this->realDbPort]);
            DB::purge('tenant');
        }
        try {
            return $fn();
        } finally {
            config(['app.role' => $role]);
            if ($broken) {
                config(['database.connections.tenant.port' => $port]);
                DB::purge('tenant');
            }
        }
    }

    private function cloudHandback(HttpRequest $request)
    {
        $body = $request->data();
        $this->handbacks[] = $body;
        if (! $this->online) {
            return Http::failedConnection('the shop internet is down');
        }
        try {
            $view = $this->asCloudDb(fn () => app(EdgeAuthorityLeaseService::class)->handback($this->cloudDevice(), (int) $body['outbox_pending'], (int) $body['failed_permanent']));
        } catch (\RuntimeException $e) {
            return Http::response(['status' => 'refused', 'failure_code' => $e->getMessage()], 422);
        }

        return Http::response(['status' => 'ok'] + $view);
    }

    protected function at(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    protected function meta(): object
    {
        return DB::connection('tenant')->table('edge_local_meta')->first();
    }

    protected function stateFile(): EdgeAuthorityStateFile
    {
        return new EdgeAuthorityStateFile();
    }

    protected function file(): array
    {
        return (array) $this->stateFile()->read();
    }

    protected function cloudLease(): ?object
    {
        return DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchId)->first();
    }

    protected function cloudFenced(): bool
    {
        config(['app.role' => 'cloud']);
        try {
            app(BranchOperatingModeService::class)->assertSaleMutationAllowed(Branch::on('tenant')->findOrFail($this->branchId));

            return false;
        } catch (\App\Exceptions\BranchLocalEdgeException) {
            return true;
        } finally {
            config(['app.role' => 'branch_server']);
        }
    }

    protected function lastBeat(): array
    {
        $this->assertNotEmpty($this->beats, 'no heartbeat was sent');

        return $this->beats[count($this->beats) - 1];
    }

    private ?string $realDbPort = null;

    /**
     * The local MySQL is gone (10 Dec): nothing listens on its port — for the probes (edge_local) AND for the app's own connection
     * (tenant), so any code that still read edge_local_meta on the DB-down path would fail the test instead of passing silently.
     */
    protected function localDatabaseDown(): void
    {
        $this->realDbPort ??= (string) config('database.connections.tenant.port');
        config(['database.connections.edge_local.port' => 1, 'database.connections.tenant.port' => 1]);
        DB::purge('edge_local');
        DB::purge('tenant');
        app()->forgetInstance(EdgeBranchContext::class);
    }

    protected function localDatabaseUp(): void
    {
        $port = $this->realDbPort ?? (string) config('database.connections.tenant.port');
        config(['database.connections.edge_local.port' => $port, 'database.connections.tenant.port' => $port]);
        DB::purge('edge_local');
        DB::purge('tenant');
        DB::setDefaultConnection('tenant');
        app()->forgetInstance(EdgeBranchContext::class);
    }
}
