<?php

namespace Tests\Feature\Edge;

use App\Services\Edge\EdgeArtifactBuilder;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * OFFLINE EDGE PRODUCTIZATION — boot the ACTUAL built restricted artifact, not the development worktree.
 *
 * Builds the real app/bootstrap/config/routes tree (with the production exclude list) into an isolated
 * directory, provides the framework via the shared vendor closure (a junction — the documented deployment
 * model: the appliance ships its own app/config/routes/bootstrap and consumes a provisioned PHP+vendor
 * runtime), then boots THAT directory's own artisan. Proves: the artifact's own bootstrap/config/routes are
 * used; the autoload is COHERENT after pruning (command discovery loads with no fatal from a removed class);
 * under APP_ROLE=branch_server only the Edge runtime routes are registered and the Cloud groups are not; and
 * an excluded Cloud class genuinely does not resolve from the artifact while the Edge runtime does.
 *
 * Windows/junction based; skips cleanly if a junction cannot be created in the sandbox.
 */
class EdgeArtifactBootTest extends TestCase
{
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            // Remove the junction first so we never recurse into the shared real vendor.
            @exec('cmd /c rmdir "' . $dir . '\\vendor" 2>&1');
            $this->rrmdir($dir);
        }
        parent::tearDown();
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '\\edge_boot_' . uniqid();
        mkdir($dir, 0755, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function buildArtifact(): string
    {
        $dest = $this->tempDir();
        (new EdgeArtifactBuilder([
            'include' => ['app', 'bootstrap', 'config', 'routes', 'database/migrations', 'lang', 'artisan', 'composer.json', 'composer.lock'],
            'exclude' => (array) config('edge.artifact.exclude'),
            'forbidden' => (array) config('edge.artifact.forbidden'),
            'runtime_dirs' => ['bootstrap/cache', 'storage/framework/cache/data', 'storage/framework/views', 'storage/framework/sessions', 'storage/logs', 'storage/app'],
        ]))->build(base_path(), $dest);

        // The appliance's provisioned runtime supplies the framework: junction the artifact's vendor to the
        // shared vendor closure. Because the junction path roots the autoloader's base dir AT THE ARTIFACT,
        // App\ classes resolve from the artifact's (pruned) app/, while framework packages resolve normally.
        @exec('cmd /c mklink /J "' . $dest . '\\vendor" "' . base_path('vendor') . '" 2>&1', $out, $code);
        if ($code !== 0 || ! is_file($dest . '\\vendor\\autoload.php')) {
            $this->markTestSkipped('could not create a vendor junction in this sandbox');
        }

        return $dest;
    }

    private function runArtisan(string $dest, string $args): \Illuminate\Contracts\Process\ProcessResult
    {
        return Process::path($dest)
            ->env(['APP_ROLE' => 'branch_server', 'EDGE_LOCAL_APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_ENV' => 'production'])
            ->run(PHP_BINARY . ' artisan ' . $args);
    }

    public function test_the_built_artifact_boots_its_own_runtime(): void
    {
        $dest = $this->buildArtifact();

        // The artifact's OWN artisan + bootstrap + vendor boot the framework.
        $version = $this->runArtisan($dest, '--version');
        $this->assertSame(0, $version->exitCode(), 'artifact artisan failed: ' . $version->errorOutput());
        $this->assertStringContainsString('Laravel Framework', $version->output());

        // Autoload coherent after pruning: command discovery boots every provider with no fatal.
        $list = $this->runArtisan($dest, 'list --no-ansi');
        $this->assertSame(0, $list->exitCode(), 'command discovery failed (a pruned class broke autoload?): ' . $list->errorOutput());
        $this->assertStringContainsString('edge:local:sync-send', $list->output());
        $this->assertStringContainsString('edge:local:backup', $list->output());
        // Q — the supervised authority worker (heartbeat + state machine + warm standby freshness) ships in the artifact.
        $this->assertStringContainsString('edge:local:authority-worker', $list->output());
        $this->assertStringContainsString('edge:local:authority-handback', $list->output());
    }

    public function test_the_booted_artifact_registers_only_the_edge_runtime_routes(): void
    {
        $dest = $this->buildArtifact();

        // route:list is itself CLI-denied on a Branch Server, so boot the artifact via a RAW php script (not an
        // artisan command, so the console boundary does not apply) and dump the routes it actually registers.
        $probe = <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$names = [];
foreach ($app->make('router')->getRoutes()->getRoutes() as $r) { if ($r->getName()) { $names[] = $r->getName(); } }
echo json_encode(['role' => config('app.role'), 'names' => $names]);
PHP;
        file_put_contents($dest . '\\route_probe.php', $probe);
        $res = Process::path($dest)
            ->env(['APP_ROLE' => 'branch_server', 'EDGE_LOCAL_APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_ENV' => 'production'])
            ->run(PHP_BINARY . ' route_probe.php');

        $this->assertSame(0, $res->exitCode(), 'artifact route probe failed: ' . $res->errorOutput());
        $data = json_decode(trim($res->output()), true);
        $this->assertIsArray($data, 'probe output: ' . $res->output());
        $this->assertSame('branch_server', $data['role'], 'the artifact booted in the branch_server role');

        $names = $data['names'];
        // Branch runtime loads ONLY edge_runtime.php — the Edge-local surface is registered...
        $this->assertTrue((bool) collect($names)->first(fn ($n) => str_starts_with((string) $n, 'edge.local.')), 'an edge.local route must be registered');
        // The ACTUAL cashier product boots from the artifact: the browser cashier page, its dine-in/recall,
        // printing and Quick Report surfaces all register on the artifact's own routes.
        foreach (['edge.local.pos.screen', 'edge.local.pos.held.index', 'edge.local.pos.restaurant.board', 'edge.local.pos.sales.receipt',
            'edge.local.pos.print-jobs.document', 'edge.local.pos.quick-report.view', 'edge.local.pos.shift.summary', 'edge.local.pos.sync.summary',
            // F1 — the offline sales-return UI boots from the artifact.
            'edge.local.pos.returns.search', 'edge.local.pos.returns.sale', 'edge.local.pos.returns.store', 'edge.local.pos.returns.show',
            // F2 — the offline supplier-finance UI (Suppliers / Supplier Ledger / Record Payment / General Journal) boots from the artifact.
            'edge.local.pos.suppliers.screen', 'edge.local.pos.suppliers.ledger', 'edge.local.pos.suppliers.payments.store',
            'edge.local.pos.finance.journal.screen', 'edge.local.pos.finance.journal.store', 'edge.local.pos.finance.events.show',
            // F3 — the offline purchase-return UI boots from the artifact.
            'edge.local.pos.purchase-returns.screen', 'edge.local.pos.purchase-returns.grn', 'edge.local.pos.purchase-returns.store',
            'edge.local.pos.health.view'] as $must) {
            $this->assertContains($must, $names, "the built artifact must register {$must}");
        }
        // ...and the Cloud groups (device API ingestion/reconcile/baseline) are NOT registered on the appliance.
        $this->assertNotContains('edge.api.sync.sales', $names);
        $this->assertNotContains('edge.api.sync.reconcile', $names);
        $this->assertNotContains('edge.api.sync.baseline', $names);
        $this->assertNotContains('edge.api.sync.supplier-finance', $names);   // F2 Cloud ingestion never registers on the appliance
        $this->assertNotContains('edge.api.supplier-finance.refresh', $names);
        $this->assertNotContains('edge.api.sync.purchase-returns', $names);   // F3 Cloud ingestion never registers on the appliance
    }

    public function test_the_built_artifact_physically_lacks_cloud_source(): void
    {
        // The shipped artifact tree itself carries no Cloud subsystem source (runtime unloadability then
        // follows from the artifact's OWN dumped autoload over this pruned tree — the deployment model below).
        $dest = $this->buildArtifact();
        foreach ([
            'app/Services/Saas', 'app/Services/Manufacturing', 'app/Http/Controllers/Central',
            'app/Services/Edge/EdgeInboundSaleIngestionService.php', 'app/Services/Finance/SupplierPayableService.php',
            // F1 / P4 — the Cloud return ingestion, returnable projection and heartbeat API are physically absent too.
            'app/Services/Edge/EdgeInboundReturnIngestionService.php', 'app/Services/Edge/EdgeReturnableSaleProjectionService.php',
            'app/Services/Edge/EdgeStandbyAdvertiser.php', 'app/Http/Controllers/Edge/EdgeInboundReturnApiController.php',
            'app/Http/Controllers/Edge/EdgeReturnableCacheApiController.php', 'app/Http/Controllers/Edge/EdgeAuthorityApiController.php',
            'app/Models/Tenant/EdgeInboundReturnIngestion.php',
            // F2 — the Cloud supplier-finance authority and ingestion are physically absent from the appliance.
            'app/Services/Finance/ManualJournalService.php', 'app/Services/Edge/EdgeSupplierFinanceProjectionService.php',
            'app/Services/Edge/EdgeInboundSupplierFinanceIngestionService.php', 'app/Http/Controllers/Edge/EdgeInboundSupplierFinanceApiController.php',
            'app/Http/Controllers/Edge/EdgeSupplierFinanceCacheApiController.php', 'app/Models/Tenant/EdgeInboundSupplierFinanceIngestion.php',
            'app/Http/Controllers/Tenant/Finance/ManualJournalController.php', 'app/Models/Tenant/Supplier.php', 'app/Models/Tenant/SupplierPayment.php',
            // F3 — the Cloud purchase-return authority, projection and ingestion are physically absent from the appliance.
            'app/Services/Purchasing/PurchaseReturnService.php', 'app/Services/Edge/EdgePurchaseReturnProjectionService.php', 'app/Services/Edge/EdgeInboundPurchaseReturnIngestionService.php',
            'app/Http/Controllers/Edge/EdgeInboundPurchaseReturnApiController.php', 'app/Models/Tenant/EdgeInboundPurchaseReturnIngestion.php', 'app/Models/Tenant/PurchaseReturn.php',
        ] as $rel) {
            $this->assertFileDoesNotExist($dest . '/' . $rel);
        }
        // The Edge runtime + shared primitives are present.
        $this->assertFileExists($dest . '/app/Services/Edge/EdgeSyncSender.php');
        $this->assertFileExists($dest . '/app/Services/Finance/JournalPostingService.php');
        // F2 — the appliance-side supplier-finance runtime ships (projection cache + local authority + envelope builder).
        foreach (['app/Services/Edge/EdgeSupplierFinanceCacheService.php', 'app/Services/Edge/EdgeLocalSupplierFinanceService.php',
            'app/Services/Edge/EdgeSupplierFinanceEnvelopeBuilder.php', 'app/Http/Controllers/Edge/EdgeLocalSupplierFinanceController.php',
            'app/Services/Edge/EdgePurchaseReturnCacheService.php', 'app/Services/Edge/EdgeLocalPurchaseReturnService.php', 'app/Http/Controllers/Edge/EdgeLocalPurchaseReturnController.php'] as $rel) {
            $this->assertFileExists($dest . '/' . $rel, "the appliance runtime must ship {$rel}");
        }
    }

    /**
     * 11 Dec 2026 (a live branch, 0.9.1): the returns copy read a constant of the Cloud-only projection class, which this artifact
     * does not contain, so every apply (and the offline return guard) died on the appliance while the developer tree passed.
     * Run that exact code INSIDE the built artifact.
     */
    public function test_the_returns_copy_code_runs_inside_the_artifact_without_cloud_classes(): void
    {
        $dest = $this->buildArtifact();
        $this->assertFileDoesNotExist($dest . '/app/Services/Edge/EdgeReturnableSaleProjectionService.php');

        // The vendor junction's autoloader can resolve App\ classes through the junction's REAL path (the developer tree,
        // which has every class), so the probe puts an App\ loader in front that loads ONLY files present in the artifact —
        // exactly what a packaged appliance can load.
        $probe = <<<'PHP'
<?php
require __DIR__ . '/vendor/autoload.php';
spl_autoload_register(function (string $class): void {
    if (! str_starts_with($class, 'App\\')) {
        return;
    }
    $file = __DIR__ . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php';
    if (! is_file($file)) {
        throw new RuntimeException('NOT_IN_ARTIFACT: ' . $class);
    }
    require $file;
}, true, true);
$app = require __DIR__ . '/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    class_exists(\App\Services\Edge\EdgeReturnableSaleProjectionService::class);
    $projection = 'loadable';
} catch (\Throwable $e) {
    $projection = 'absent';
}
try {
    $c = \App\Services\Edge\EdgeReturnableSaleCacheService::class;
    $q = $c::scopeReturnable(\Illuminate\Support\Facades\DB::connection()->query()->from('sales_orders'));
    echo json_encode(['ok' => true, 'projection' => $projection, 'delta' => $c::packageMode(['mode' => 'delta']), 'full' => $c::packageMode([]), 'bindings' => $q->getBindings()]);
} catch (\Throwable $e) {
    echo json_encode(['ok' => false, 'projection' => $projection, 'error' => get_class($e) . ': ' . mb_substr($e->getMessage(), 0, 300)]);
}
PHP;
        file_put_contents($dest . '\\returns_probe.php', $probe);
        $res = Process::path($dest)
            ->env(['APP_ROLE' => 'branch_server', 'EDGE_LOCAL_APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'APP_ENV' => 'production'])
            ->run(PHP_BINARY . ' returns_probe.php');

        $data = json_decode(trim($res->output()), true);
        $this->assertIsArray($data, 'probe output: ' . $res->output() . ' ' . $res->errorOutput());
        $this->assertSame('absent', $data['projection'], 'the probe must not be able to load the Cloud-only projection (else it proves nothing)');
        $this->assertTrue($data['ok'], 'the returns copy code failed inside the artifact: ' . ($data['error'] ?? ''));
        $this->assertSame('delta', $data['delta']);
        $this->assertSame('full', $data['full']);
        $this->assertSame(['paid', 'partially_returned', 'cloud_mirror', 'paid', 'partially_returned'], $data['bindings']);
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }
}
