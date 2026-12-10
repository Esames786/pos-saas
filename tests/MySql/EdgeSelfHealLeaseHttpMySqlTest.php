<?php

namespace Tests\MySql;

use App\Exceptions\BranchLocalEdgeException;
use App\Models\Tenant\Branch;
use App\Services\Edge\BranchOperatingModeService;
use App\Services\Edge\EdgeAuthorityLeaseService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MySql\Support\TenantFixtures;

/**
 * EDGE 0.9.1 (contracts K1 + K2) — the Cloud lease over REAL device-authenticated HTTP:
 *
 *   K1  a heartbeat may carry `health` {db ok|down|corrupt|healing, …}: stored on the lease (down/corrupt → sick), validated
 *       apart from the beat (an invalid block is dropped, the beat is still accepted), absent = unchanged (a 0.9.0 appliance
 *       stays "unknown"). A SICK Branch Server that keeps beating keeps the Online POS open; SILENCE still fences.
 *       Every answer carries detached / detached_at / detach_reason.
 *   K2  Detach (Owner): the Online POS is never fenced again — not by expiry, not by a later beat — until Re-attach; a detached
 *       device's `local_active` is refused 409 EDGE_DETACHED (nothing written); Detach while the Branch Server holds
 *       authority needs the typed confirmation; Re-attach clears the mark and the next beat re-arms the fence.
 */
class EdgeSelfHealLeaseHttpMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;

    private const TENANT_CODE = 'e10heal';

    private string $heartbeatUri;
    private string $secret = 'heal-device-secret';
    private int $tenantId;
    private string $deviceUuid;
    private int $branchId;
    private int $ownerId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->heartbeatUri = 'http://' . config('tenancy.central_domain') . '/api/edge/authority/heartbeat';
        $this->deviceUuid = (string) Str::uuid();

        $m = DB::connection('master');
        $m->table('tenant_databases')->where('db_database', $this->tenantDb)->delete();
        $m->table('tenants')->where('tenant_code', self::TENANT_CODE)->delete();
        $this->tenantId = $m->table('tenants')->insertGetId([
            'tenant_code' => self::TENANT_CODE, 'business_name' => 'Edge Heal', 'owner_name' => 'Owner',
            'status' => 'active', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $c = config('database.connections.tenant');
        $m->table('tenant_databases')->insert([
            'tenant_id' => $this->tenantId, 'db_connection' => 'tenant', 'db_host' => $c['host'], 'db_port' => (int) $c['port'],
            'db_database' => $this->tenantDb, 'db_username' => $c['username'], 'db_password' => null,
            'migration_status' => 'completed', 'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::setDefaultConnection('tenant');
        Artisan::call('migrate', ['--database' => 'tenant', '--path' => 'database/migrations/edge', '--force' => true]);
        $this->cleanTenant(['edge_branch_authority_leases', 'terminals', 'branches', 'users']);
        $this->branchId = $this->makeBranch(['name' => 'Heal Branch']);
        $this->ownerId = $this->makeUser(['default_branch_id' => $this->branchId, 'name' => 'Owner Person']);
        DB::setDefaultConnection('master');

        $m->table('edge_devices')->insert([
            'public_uuid' => $this->deviceUuid, 'tenant_id' => $this->tenantId, 'branch_id' => $this->branchId,
            'installation_uuid' => (string) Str::uuid(), 'device_name' => 'heal-box', 'device_secret_hash' => hash('sha256', $this->secret),
            'status' => 'active', 'active_slot' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        config(['edge.authority.ttl_seconds' => 60]);
        // Whole seconds: the TIMESTAMP columns round fractions; +59 / +61 must stay unambiguous.
        Carbon::setTestNow(Carbon::now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            $m = DB::connection('master');
            $m->table('edge_devices')->where('public_uuid', $this->deviceUuid)->delete();
            $m->table('tenant_databases')->where('db_database', $this->tenantDb)->delete();
            $m->table('tenants')->where('tenant_code', self::TENANT_CODE)->delete();
        } catch (\Throwable $e) {
        }
        parent::tearDown();
    }

    private function beat(int $seq, string $state = 'standby', ?array $health = null, array $extra = []): \Illuminate\Testing\TestResponse
    {
        $body = ['seq' => $seq, 'edge_state' => $state] + ($health !== null ? ['health' => $health] : []) + $extra;

        return $this->postJson($this->heartbeatUri, $body, ['X-Edge-Device-ID' => $this->deviceUuid, 'Authorization' => 'Bearer ' . $this->secret]);
    }

    private function lease(): ?object
    {
        return DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchId)->first();
    }

    private function leases(): EdgeAuthorityLeaseService
    {
        return app(EdgeAuthorityLeaseService::class);
    }

    private function cloudFenced(): bool
    {
        DB::setDefaultConnection('tenant');
        try {
            app(BranchOperatingModeService::class)->assertSaleMutationAllowed(Branch::on('tenant')->findOrFail($this->branchId));

            return false;
        } catch (BranchLocalEdgeException $e) {
            return true;
        } finally {
            DB::setDefaultConnection('master');
        }
    }

    private function advance(int $seconds): void
    {
        Carbon::setTestNow(Carbon::now()->addSeconds($seconds));
    }

    /* ── K1 ─────────────────────────────────────────────────────────────────────────────────────────────────────── */

    public function test_the_health_block_is_optional_mapped_stored_and_an_invalid_one_never_refuses_the_beat(): void
    {
        // A 0.9.0 appliance: no block → nothing stored ("unknown"); the answer already carries the detach facts.
        $r = $this->beat(1)->assertOk();
        $this->assertFalse($r->json('detached'));
        $this->assertNull($r->json('detached_at'));
        $this->assertNull($r->json('detach_reason'));
        $l = $this->lease();
        $this->assertNull($l->edge_health);
        $this->assertNull($l->edge_health_reason);
        $this->assertNull($l->edge_health_at);

        // ok / corrupt / down / healing → ok / sick / sick / healing, with the reason and the time of the report.
        $this->advance(10);
        $this->beat(2, 'standby', ['db' => 'ok', 'can_take_over' => true, 'reason' => null, 'since' => null, 'heal' => null])->assertOk();
        $this->assertSame(['ok', null, now()->format('Y-m-d H:i:s')], [$this->lease()->edge_health, $this->lease()->edge_health_reason, $this->lease()->edge_health_at]);
        $this->advance(10);
        $this->beat(3, 'standby', ['db' => 'corrupt', 'can_take_over' => false, 'reason' => 'local database table sales_orders is damaged', 'since' => now()->subMinutes(3)->toIso8601String()])->assertOk();
        $this->assertSame(['sick', 'local database table sales_orders is damaged'], [$this->lease()->edge_health, $this->lease()->edge_health_reason]);
        $this->advance(10);
        $this->beat(4, 'standby', ['db' => 'down', 'can_take_over' => false, 'reason' => 'local database is not running'])->assertOk();
        $this->assertSame(['sick', 'local database is not running'], [$this->lease()->edge_health, $this->lease()->edge_health_reason]);
        $this->advance(10);
        $this->beat(5, 'standby', ['db' => 'healing', 'can_take_over' => false, 'reason' => 'rebuilding from the Cloud',
            'heal' => ['phase' => 'rebuild', 'last_result' => null, 'last_heal_at' => now()->toIso8601String()]])->assertOk();
        $healing = $this->lease();
        $this->assertSame(['healing', 'rebuilding from the Cloud'], [$healing->edge_health, $healing->edge_health_reason]);

        // A beat WITHOUT the block leaves the three columns exactly as they are.
        $this->advance(10);
        $this->beat(6)->assertOk();
        $this->assertSame([$healing->edge_health, $healing->edge_health_reason, $healing->edge_health_at], [$this->lease()->edge_health, $this->lease()->edge_health_reason, $this->lease()->edge_health_at]);

        // INVALID blocks are dropped — the beat is still accepted (seq advances, the lease renews), nothing about health changes.
        $invalid = [
            ['db' => 'exploded'],                                           // unknown db value
            ['can_take_over' => true],                                      // db missing
            ['db' => 'ok', 'reason' => str_repeat('x', 191)],               // reason too long
            ['db' => 'ok', 'can_take_over' => 'perhaps'],                   // not a bool
            ['db' => 'ok', 'since' => 'last tuesday-ish'],                  // not a date
            ['db' => 'ok', 'heal' => 'busy'],                               // heal not an object
        ];
        $seq = 7;
        foreach ($invalid as $block) {
            $this->advance(5);
            $this->beat($seq, 'standby', $block)->assertOk()->assertJsonPath('seq', $seq);
            $after = $this->lease();
            $this->assertSame((int) $seq, (int) $after->heartbeat_seq, 'the beat itself was accepted: ' . json_encode($block));
            $this->assertSame(now()->format('Y-m-d H:i:s'), $after->last_heartbeat_at);
            $this->assertSame([$healing->edge_health, $healing->edge_health_reason, $healing->edge_health_at], [$after->edge_health, $after->edge_health_reason, $after->edge_health_at], 'dropped: ' . json_encode($block));
            $seq++;
        }
        // Not an object at all.
        $this->advance(5);
        $this->beat($seq, 'standby', null, ['health' => 'sick'])->assertOk();
        $this->assertSame('healing', $this->lease()->edge_health);
    }

    public function test_a_sick_branch_server_that_keeps_beating_keeps_the_online_pos_open_and_silence_still_fences(): void
    {
        $this->beat(1, 'standby', ['db' => 'corrupt', 'can_take_over' => false, 'reason' => 'local database problem'])->assertOk()->assertJsonPath('fenced', false);
        $this->assertFalse($this->cloudFenced(), 'sick but beating: the Online POS keeps selling');
        for ($seq = 2; $seq <= 4; $seq++) {
            $this->advance(50);
            $this->beat($seq, 'standby', ['db' => 'corrupt', 'can_take_over' => false, 'reason' => 'local database problem'])->assertOk()->assertJsonPath('fenced', false);
            $this->assertFalse($this->cloudFenced());
        }
        $this->assertSame('sick', $this->lease()->edge_health);

        // SILENCE (no beat for longer than the lease): fenced exactly as before 0.9.1 — sick or not.
        $this->advance(61);
        $this->assertTrue($this->cloudFenced(), 'a silent Branch Server still fences the Online POS');
        try {
            DB::setDefaultConnection('tenant');
            app(BranchOperatingModeService::class)->assertSaleMutationAllowed(Branch::on('tenant')->findOrFail($this->branchId));
            $this->fail('expected the fence');
        } catch (BranchLocalEdgeException $e) {
            $this->assertSame(BranchLocalEdgeException::CODE_BRANCH_SERVER_UNREACHABLE, $e->reasonCode, 'labelled as Branch Server unreachable');
            $this->assertNotNull($e->lastHeartbeatAt);
        } finally {
            DB::setDefaultConnection('master');
        }
    }

    /* ── K2 ─────────────────────────────────────────────────────────────────────────────────────────────────────── */

    public function test_detach_never_fences_refuses_local_active_and_reattach_re_arms_on_the_next_beat(): void
    {
        $this->beat(1)->assertOk();
        $result = $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, 'PC broken, waiting for repair', false);
        $this->assertFalse($result['was_edge_holder']);
        $l = $this->lease();
        $this->assertNotNull($l->detached_at);
        $this->assertSame($this->ownerId, (int) $l->detached_by_user_id);
        $this->assertSame('PC broken, waiting for repair', $l->detach_reason);
        $this->assertSame('cloud', $l->holder);
        $this->assertNotNull($l->released_at, 'the same release as the operator command ran');
        $this->assertFalse($this->cloudFenced());

        // Expiry while detached: never fenced.
        $this->advance(300);
        $this->assertFalse($this->cloudFenced(), 'blocksCloud is false FIRST while detached');

        // A later beat is STORED (seq, health, last beat) but never fences — unlike a plain release.
        $r = $this->beat(2, 'standby', ['db' => 'ok', 'can_take_over' => true])->assertOk();
        $r->assertJsonPath('detached', true)->assertJsonPath('detach_reason', 'PC broken, waiting for repair')->assertJsonPath('fenced', false);
        $this->assertNotNull($r->json('detached_at'));
        $l = $this->lease();
        $this->assertSame([2, 'ok', now()->format('Y-m-d H:i:s')], [(int) $l->heartbeat_seq, $l->edge_health, $l->last_heartbeat_at]);
        $this->assertNotNull($l->detached_at, 'a heartbeat never undoes a Detach');
        $this->advance(300);
        $this->assertFalse($this->cloudFenced(), 'silence after a detached beat: still never fenced');

        // local_active from a detached device: 409 EDGE_DETACHED, nothing written.
        $before = (array) $this->lease();
        $this->beat(3, 'local_active')->assertStatus(409)
            ->assertJsonPath('failure_code', 'EDGE_DETACHED')->assertJsonPath('detached', true)->assertJsonPath('seq', 2);
        $this->assertSame($before, (array) $this->lease(), 'the Cloud never hands authority to a detached Branch Server');
        $this->assertFalse($this->cloudFenced());

        // Detach twice → refused; Re-attach of a SILENT device warns (silent_seconds) and does not fence on the click.
        try {
            $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, null, false);
            $this->fail('already detached');
        } catch (\RuntimeException $e) {
            $this->assertSame(EdgeAuthorityLeaseService::DETACH_ALREADY_DETACHED, $e->getMessage());
        }
        $re = $this->leases()->reattach($this->branchId, $this->ownerId);
        $this->assertSame(300, $re['silent_seconds']);
        $l = $this->lease();
        $this->assertSame([null, null, null], [$l->detached_at, $l->detached_by_user_id, $l->detach_reason]);
        $this->assertFalse($this->cloudFenced(), 'Re-attach of a silent Branch Server does not pause the Online POS by itself');
        try {
            $this->leases()->reattach($this->branchId, $this->ownerId);
            $this->fail('not detached');
        } catch (\RuntimeException $e) {
            $this->assertSame(EdgeAuthorityLeaseService::REATTACH_NOT_DETACHED, $e->getMessage());
        }

        // The NEXT beat re-arms the fence exactly as today: silence fences again; local_active is accepted again.
        $this->advance(5);
        $this->beat(3)->assertOk()->assertJsonPath('detached', false);
        $this->assertFalse($this->cloudFenced());
        $this->advance(61);
        $this->assertTrue($this->cloudFenced(), 're-armed: silence fences');
        $this->beat(4, 'local_active')->assertOk()->assertJsonPath('holder', 'edge')->assertJsonPath('fenced', true);
        $this->assertTrue($this->cloudFenced());
    }

    public function test_reattach_of_a_beating_branch_server_protects_again_at_once(): void
    {
        $this->beat(1)->assertOk();
        $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, null, false);
        $this->advance(20);
        $this->beat(2)->assertOk()->assertJsonPath('detached', true);
        $re = $this->leases()->reattach($this->branchId, $this->ownerId);
        $this->assertSame(0, $re['silent_seconds']);
        $this->assertNull($this->lease()->released_at, 'a live lease stays live');
        $this->advance(61);
        $this->assertTrue($this->cloudFenced(), 'protected again without waiting for another beat');
    }

    public function test_detach_while_the_branch_server_sells_offline_needs_the_typed_confirmation(): void
    {
        $this->beat(1)->assertOk();
        $this->advance(5);
        $this->beat(2, 'local_active')->assertOk()->assertJsonPath('holder', 'edge');
        $this->assertTrue($this->cloudFenced());

        try {
            $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, null, false);
            $this->fail('expected the typed-confirmation refusal');
        } catch (\RuntimeException $e) {
            $this->assertSame(EdgeAuthorityLeaseService::DETACH_NEEDS_TYPED_CONFIRMATION, $e->getMessage());
        }
        $this->assertNull($this->lease()->detached_at, 'nothing changed');
        $this->assertTrue($this->cloudFenced());

        $result = $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, 'selling offline, PC failing', true);
        $this->assertTrue($result['was_edge_holder']);
        $this->assertSame('cloud', $this->lease()->holder);
        $this->assertFalse($this->cloudFenced(), 'the Online POS sells again at once');

        // The appliance keeps asserting local_active: refused (it must stand down); a standby beat is stored, never fences.
        $this->advance(5);
        $this->beat(3, 'local_active')->assertStatus(409)->assertJsonPath('failure_code', 'EDGE_DETACHED');
        $this->beat(3, 'standby')->assertOk()->assertJsonPath('detached', true)->assertJsonPath('fenced', false);
        $this->advance(120);
        $this->assertFalse($this->cloudFenced());
    }

    public function test_a_paired_branch_that_never_beat_can_be_detached_and_its_first_beat_never_fences(): void
    {
        $this->assertNull($this->lease());
        $this->leases()->detach($this->branchId, $this->deviceUuid, $this->ownerId, null, false);
        $this->assertNotNull($this->lease()->detached_at);
        $this->beat(1)->assertOk()->assertJsonPath('detached', true);
        $this->advance(200);
        $this->assertFalse($this->cloudFenced());
        try {
            $this->leases()->detach($this->branchId + 999, '', $this->ownerId, null, false);
            $this->fail('no Branch Server');
        } catch (\RuntimeException $e) {
            $this->assertSame(EdgeAuthorityLeaseService::DETACH_NO_BRANCH_SERVER, $e->getMessage());
        }
    }
}
