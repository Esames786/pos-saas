<?php

namespace Tests\Feature\Edge;

use App\Http\Middleware\EnsureEdgeAuthenticated;
use App\Http\Middleware\EnsureEdgeBranchBound;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeAuthorityStateFile;
use App\Services\Edge\SelfHeal\EdgeLocalRepairNotice;
use App\Services\Edge\SelfHeal\EdgeSelfHealService;
use Illuminate\Auth\SessionGuard;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use LogicException;
use RuntimeException;
use Tests\TestCase;

/**
 * EDGE 0.9.1 SELF-HEAL (D3) — the Branch Server's own pages while its local database is down or being rebuilt: a plain
 * "Branch Server is repairing itself, step X, about N minutes. The Online POS keeps working. Nothing to press." built from the
 * state file only, in the local login layout (no form, no login without a database) or as 503 JSON for the page's own calls.
 * Never a 500, never a stack or an SQLSTATE; a genuine bug still surfaces as one.
 *
 * Boots AS a branch_server (APP_ROLE before boot, like EdgeLocalAuthHttpTest). "Down" = the Edge-local connection points at a
 * closed port; "never touched" = the connection's driver throws a non-database LogicException the moment it is resolved.
 */
class EdgeLocalRepairNoticeHttpTest extends TestCase
{
    private string $stateDir;

    protected function setUp(): void
    {
        putenv('APP_ROLE=branch_server');
        $_ENV['APP_ROLE'] = 'branch_server';
        $_SERVER['APP_ROLE'] = 'branch_server';
        $key = 'base64:' . base64_encode(random_bytes(32));
        putenv("EDGE_LOCAL_APP_KEY={$key}");
        $_ENV['EDGE_LOCAL_APP_KEY'] = $key;
        $_SERVER['EDGE_LOCAL_APP_KEY'] = $key;
        parent::setUp();
        $this->stateDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-repair-' . bin2hex(random_bytes(4));
        mkdir($this->stateDir, 0777, true);
        config(['edge.state.dir' => $this->stateDir]);
    }

    protected function tearDown(): void
    {
        EdgeSelfHealService::removeTree($this->stateDir);
        putenv('APP_ROLE');
        unset($_ENV['APP_ROLE'], $_SERVER['APP_ROLE']);
        putenv('EDGE_LOCAL_APP_KEY');
        unset($_ENV['EDGE_LOCAL_APP_KEY'], $_SERVER['EDGE_LOCAL_APP_KEY']);
        parent::tearDown();
    }

    private function state(array $values): void
    {
        (new EdgeAuthorityStateFile($this->stateDir))->update(fn (array $s) => array_replace($s, $values), 'test');
    }

    /** The local MySQL is down: a closed port on loopback (connection refused at once). */
    private function databaseDown(): void
    {
        config(['database.connections.edge_local' => ['driver' => 'mysql', 'host' => '127.0.0.1', 'port' => '1', 'database' => 'bingoo_edge_local',
            'username' => 'bingoo_edge', 'password' => 'x', 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'options' => [\PDO::ATTR_TIMEOUT => 2]]]);
        DB::purge('tenant');
        DB::purge('edge_local');
    }

    /** Any use of the Edge-local database fails with a NON-database error (a 500 if anything touched it). */
    private function databaseMustNotBeTouched(): void
    {
        DB::extend('e10s3_untouchable', function () {
            throw new LogicException('DATABASE_TOUCHED');
        });
        config(['database.connections.edge_local' => ['driver' => 'e10s3_untouchable', 'database' => 'none', 'prefix' => '']]);
        DB::purge('tenant');
        DB::purge('edge_local');
    }

    private function signedInSession(): array
    {
        return ['login_tenant_' . sha1(SessionGuard::class) => 7];
    }

    private function healRunning(string $phase = 'schema'): void
    {
        $this->state(['edge_state' => 'standby', 'heal' => ['phase' => $phase, 'started_at' => now()->subMinutes(4)->toIso8601String(), 'heal_id' => 'h-test', 'kind' => 'datadir']]);
    }

    public function test_while_a_heal_runs_every_page_shows_the_notice_from_the_state_file_without_touching_the_database(): void
    {
        $this->databaseMustNotBeTouched();
        $this->healRunning('schema');
        $this->state(['takeover' => ['id' => 'sw-9', 'source' => 'switch', 'status' => 'pending', 'phase' => 'healing', 'requested_by' => 'Owner (E1)']]);
        $before = (new EdgeAuthorityStateFile($this->stateDir))->read()['takeover'];

        foreach (['/edge/local/pos', '/edge/local/pos/health', '/edge/local/login'] as $url) {
            $r = $this->withSession($this->signedInSession())->get($url);
            $r->assertStatus(503);
            $r->assertHeader('Retry-After', '30');
            $r->assertSee('Branch Server is repairing itself');
            $r->assertSee('Step 5 of 8: building the tables. About 11 minutes.');
            $r->assertSee('The Online POS keeps working: keep selling there.');
            $r->assertSee('Your Switch to Offline is kept: it finishes by itself after the repair.');
            $r->assertSee('Nothing to press: this page refreshes by itself.');
            $r->assertSee('http-equiv="refresh"', false);
            $r->assertDontSee('edge-login-form', false);   // no login without a database
            $r->assertDontSee('DATABASE_TOUCHED');
        }
        // the cashier page's own calls + the status page's switch poll: 503 JSON the page understands
        $j = $this->withSession($this->signedInSession())->getJson('/edge/local/pos/authority/switch-status');
        $j->assertStatus(503)->assertJson(['repairing' => true, 'healing' => true, 'switch' => null, 'phase' => 'schema', 'step' => 5, 'steps' => 8, 'minutes' => 11, 'selling' => 'cloud', 'switch_pending' => true]);
        $this->withSession($this->signedInSession())->postJson('/edge/local/pos/sales', ['x' => 1])->assertStatus(503)->assertJson(['repairing' => true]);

        $this->assertSame($before, (new EdgeAuthorityStateFile($this->stateDir))->read()['takeover'], 'the recorded switch is kept for the worker to finish');
    }

    public function test_a_database_that_is_simply_down_is_the_same_plain_notice_not_a_500(): void
    {
        $this->databaseDown();
        $this->state(['edge_state' => 'standby']);

        $r = $this->withSession($this->signedInSession())->get('/edge/local/pos');   // the session guard asks the users table
        $r->assertStatus(503);
        $r->assertSee('Branch Server is repairing itself');
        $r->assertSee('Step 1 of 8: checking the database. About 5 minutes.');
        $r->assertDontSee('SQLSTATE');
        $r->assertDontSee('Exception');

        $this->get('/edge/local/login')->assertStatus(503)->assertSee('checking the database')->assertDontSee('SQLSTATE');

        $j = $this->withSession($this->signedInSession())->getJson('/edge/local/pos/sync/summary');
        $j->assertStatus(503)->assertJson(['repairing' => true, 'step' => 1, 'minutes' => 5]);
        $this->assertStringNotContainsString('SQLSTATE', $j->getContent());
    }

    public function test_a_login_while_the_database_is_down_never_shows_a_raw_database_error(): void
    {
        $this->databaseDown();
        $r = $this->post('/edge/local/login', ['employee_code' => 'E1', 'credential' => 'not-used-123']);
        $r->assertStatus(503);
        $r->assertSee('Branch Server is repairing itself');
        $r->assertDontSee('SQLSTATE');
        $this->assertNull(session('errors'), 'no error bag with a database message');
    }

    public function test_switch_to_offline_pressed_as_the_database_goes_down_is_the_notice_not_refused_sqlstate(): void
    {
        $this->databaseDown();
        $this->state(['edge_state' => 'standby']);
        $owner = new class extends User {
            public function can($abilities, $arguments = []): bool
            {
                return true;
            }
        };
        $owner->forceFill(['id' => 7, 'name' => 'Owner', 'employee_code' => 'E1']);
        $r = $this->withoutMiddleware([EnsureEdgeAuthenticated::class, EnsureEdgeBranchBound::class])->actingAs($owner, 'tenant')
            ->postJson('/edge/local/pos/authority/switch-offline', ['confirm' => 'yes']);

        $r->assertStatus(503)->assertJson(['repairing' => true]);
        $this->assertStringNotContainsString('SQLSTATE', $r->getContent());
        $this->assertStringNotContainsString('refused', $r->getContent());
    }

    public function test_the_notice_reports_a_retry_or_the_one_human_action_and_who_sells(): void
    {
        $now = time();
        $failed = ['phase' => 'failed', 'result' => 'unsafe', 'started_at' => date('c', $now - 600), 'finished_at' => date('c', $now - 300),
            'last_good_at' => date('c', $now - 7200), 'retryable' => true, 'next_retry_at' => date('c', $now + 7 * 60 - 5)];
        $v = (new EdgeLocalRepairNotice(['edge_state' => 'standby', 'heal' => $failed], $now))->view();
        $this->assertSame('Branch Server is repairing itself', $v['title']);
        $this->assertContains('It tries again by itself in about 7 minutes.', $v['lines']);
        $this->assertFalse($v['needs_help']);

        $v = (new EdgeLocalRepairNotice(['edge_state' => 'local_active', 'heal' => ['retryable' => false] + $failed], $now))->view();
        $this->assertSame('Branch Server needs help', $v['title']);
        $this->assertTrue($v['needs_help']);
        $this->assertSame(['It could not repair itself. Nothing was deleted: the damaged database is kept.', 'Sales already saved on this Branch Server are kept.', 'Call Bingoo support.'], $v['lines']);

        // a heal that failed BEFORE the last healthy check is history, not the reason for a page error now
        $old = ['last_good_at' => date('c', $now - 60)] + $failed;
        $this->assertFalse((new EdgeLocalRepairNotice(['heal' => $old], $now))->healUnresolved());

        foreach (['detecting' => [1, 18], 'moving_aside' => [3, 14], 'loading_snapshot' => [6, 5], 'verifying' => [8, 1]] as $phase => [$step, $min]) {
            $v = (new EdgeLocalRepairNotice(['heal' => ['phase' => $phase]], $now))->view();
            $this->assertSame([$step, $min], [$v['step'], $v['minutes']], $phase);
        }
    }

    public function test_a_genuine_bug_is_never_hidden_behind_the_notice(): void
    {
        $request = Request::create('/edge/local/pos', 'GET');
        $sqlBug = new QueryException('tenant', 'select nope from', [], new \PDOException('SQLSTATE[42S22]: Column not found: 1054 Unknown column'));
        $lost = new QueryException('tenant', 'select 1', [], new \PDOException('SQLSTATE[HY000] [2002] No connection could be made because the target machine actively refused it'));

        $this->assertNull(EdgeLocalRepairNotice::respond(new RuntimeException('a bug'), $request), 'not a database error');
        $this->assertNull(EdgeLocalRepairNotice::respond($sqlBug, $request), 'an SQL error with a healthy history is a bug');
        $this->assertSame(503, EdgeLocalRepairNotice::respond($lost, $request)?->getStatusCode(), 'a lost connection is the notice');
        $this->assertNull(EdgeLocalRepairNotice::respond($lost, Request::create('/somewhere-else', 'GET')), 'only the Branch Server pages');

        $this->healRunning('schema');
        $this->assertSame(503, EdgeLocalRepairNotice::respond($sqlBug, $request)?->getStatusCode(), 'mid-rebuild, a missing table/column is the repair');

        config(['app.role' => null]);
        putenv('APP_ROLE');
        unset($_ENV['APP_ROLE'], $_SERVER['APP_ROLE']);
        $this->assertNull(EdgeLocalRepairNotice::respond($lost, $request), 'never on the Cloud');
    }
}
