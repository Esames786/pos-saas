<?php

namespace Tests;

use App\Services\Edge\EdgeTenantMigrationManifest;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /** 0.9.1 K3: this test's own Edge state dir (state/authority.json, heal.request, loop lock) — never shared between tests. */
    private ?string $edgeStateDirForTest = null;

    /** @var array{0:string|false, 1:mixed, 2:mixed} the EDGE_STATE_DIR environment before this test (getenv, $_ENV, $_SERVER) */
    private array $edgeStateEnvBefore = [false, null, null];

    /**
     * OWNER DECISION (16 Nov 2026, item 5): an OWNER_REVIEW_REQUIRED tenant migration whose OWNER_APPROVAL is still
     * PENDING is a fail-closed RELEASE BLOCKER (plan, db-init, upgrade, artifact build, update install). The suites
     * exercise an INSTALLABLE tree, so every test starts with the real manifest's pending approvals granted by a
     * test-only marker (never an owner approval; ignored outside PHPUnit). The REAL approval state is asserted by
     * EdgeTenantMigrationManifestTest and EdgeTenantMigrationGateMySqlTest, which clear this seam explicitly.
     *
     * 0.9.1 SELF-HEAL (K3): every authority write also writes the appliance state file. Each test gets a FRESH state directory
     * (a sub-folder of EDGE_STATE_DIR when the runner sets one, else of the system temp dir) — exported to the environment too, so
     * an appliance subprocess a test starts reads the same file — and it is removed afterwards. Without this, a last ack, a
     * sequence or a pending switch left by one test would leak into the next one's lapse / takeover decisions.
     */
    protected function setUp(): void
    {
        $this->isolateEdgeStateDir();
        parent::setUp();
        config(['edge.state.dir' => $this->edgeStateDirForTest]);
        EdgeTenantMigrationManifest::overrideForTests(EdgeTenantMigrationManifest::load(base_path(), ignoreTestOverride: true)->withOwnerApprovalsGrantedForTests());
    }

    protected function tearDown(): void
    {
        EdgeTenantMigrationManifest::overrideForTests(null);
        parent::tearDown();
        $this->restoreEdgeStateDir();
    }

    /** This test's Edge state directory (created lazily by the state file). */
    protected function edgeStateDir(): string
    {
        return (string) $this->edgeStateDirForTest;
    }

    private function isolateEdgeStateDir(): void
    {
        $this->edgeStateEnvBefore = [getenv('EDGE_STATE_DIR'), $_ENV['EDGE_STATE_DIR'] ?? null, $_SERVER['EDGE_STATE_DIR'] ?? null];
        $base = $this->edgeStateEnvBefore[0];
        $base = is_string($base) && trim($base) !== '' ? rtrim($base, '/\\') : rtrim(sys_get_temp_dir(), '/\\') . DIRECTORY_SEPARATOR . 'bingoo-edge-state-tests';
        $this->edgeStateDirForTest = $base . DIRECTORY_SEPARATOR . 't' . getmypid() . '-' . bin2hex(random_bytes(5));
        putenv('EDGE_STATE_DIR=' . $this->edgeStateDirForTest);
        $_ENV['EDGE_STATE_DIR'] = $_SERVER['EDGE_STATE_DIR'] = $this->edgeStateDirForTest;
    }

    private function restoreEdgeStateDir(): void
    {
        [$env, $envArr, $server] = $this->edgeStateEnvBefore;
        if ($env === false) {
            putenv('EDGE_STATE_DIR');
        } else {
            putenv('EDGE_STATE_DIR=' . $env);
        }
        if ($envArr === null) {
            unset($_ENV['EDGE_STATE_DIR']);
        } else {
            $_ENV['EDGE_STATE_DIR'] = $envArr;
        }
        if ($server === null) {
            unset($_SERVER['EDGE_STATE_DIR']);
        } else {
            $_SERVER['EDGE_STATE_DIR'] = $server;
        }
        $dir = $this->edgeStateDirForTest;
        $this->edgeStateDirForTest = null;
        if ($dir !== null && is_dir($dir)) {
            foreach (array_merge(glob($dir . DIRECTORY_SEPARATOR . '*') ?: [], glob($dir . DIRECTORY_SEPARATOR . '.*') ?: []) as $f) {
                if (is_file($f)) {
                    @unlink($f);
                }
            }
            @rmdir($dir);
        }
    }
}
