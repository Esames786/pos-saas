<?php

namespace Tests\Unit\Edge;

use App\Services\Edge\EdgeArtifactBuilder;
use Tests\TestCase;

/**
 * 11 Dec 2026 (a live branch, 0.9.1): the Branch Server's returns copy was never saved. EdgeReturnableSaleCacheService read
 * EdgeReturnableSaleProjectionService::MODE_DELTA — a Cloud-only class the package physically leaves out
 * (config edge.artifact.exclude) — so every apply died on an autoload include error and the appliance pulled the full
 * ~12 MB package again on every tick. Its return guard (scopeReturnable) had read the same class's RETURNABLE_STATUSES
 * since 18 Oct, so the offline returns screen could not work on a packaged appliance either. The LAB never saw it: the
 * developer tree has every class.
 *
 * The guard: no Edge appliance file that SHIPS may name an app class that does NOT ship — in code, not in comments.
 * A Cloud-only code path that legitimately lives in a shipped file is listed below by name, with the reason.
 */
class EdgeApplianceCloudOnlyReferenceTest extends TestCase
{
    /** shipped file => Cloud-only classes it may name, because that code only ever runs on the Cloud. */
    private const CLOUD_PATHS = [
        // device revoke (Cloud Offline Edge screen) rotates the branch recovery key at the Cloud authority
        'app/Services/Edge/EdgePairingService.php' => ['App\\Services\\Edge\\EdgeBackupRecoveryAuthority'],
        // the switchover report is read by the Cloud Offline Edge screen (ingestion rows exist only on the Cloud)
        'app/Services/Edge/EdgeSwitchoverReportService.php' => ['App\\Models\\Tenant\\EdgeInboundSaleIngestion', 'App\\Services\\Edge\\EdgeInboundSaleIngestionService'],
        // the Cloud entitlement check (plans / subscriptions); the release lookup is guarded by isBranchServer() + class_exists
        'app/Services/Edge/OfflineEdgeEntitlementService.php' => ['App\\Services\\Edge\\Cloud\\ReleaseRegistry', 'App\\Services\\Saas\\TenantSubscriptionAccessService'],
    ];

    public function test_shipped_edge_code_never_names_a_class_the_package_leaves_out(): void
    {
        [$shipped, $leftOut] = $this->packageSplit();
        $this->assertArrayHasKey('App\\Services\\Edge\\EdgeReturnableSaleProjectionService', $leftOut, 'the projection is Cloud-only (the premise of this guard)');
        $this->assertContains('app/Services/Edge/EdgeReturnableSaleCacheService.php', $shipped, 'the returns copy ships');

        $found = [];
        foreach ($shipped as $rel) {
            if (! $this->isEdgeApplianceCode($rel)) {
                continue;
            }
            foreach ($this->namedClasses($rel, $leftOut) as $fq) {
                if (! in_array($fq, self::CLOUD_PATHS[$rel] ?? [], true)) {
                    $found[] = "{$rel} -> {$fq}";
                }
            }
        }

        $this->assertSame([], $found, "shipped Edge code names classes the Branch Server package does not contain:\n" . implode("\n", $found));
    }

    public function test_the_cloud_paths_list_names_only_real_references(): void
    {
        [, $leftOut] = $this->packageSplit();
        foreach (self::CLOUD_PATHS as $rel => $classes) {
            $named = $this->namedClasses($rel, $leftOut);
            foreach ($classes as $fq) {
                $this->assertArrayHasKey($fq, $leftOut, "{$fq} is listed as Cloud-only but ships — remove it from CLOUD_PATHS");
                $this->assertContains($fq, $named, "{$rel} no longer names {$fq} — remove it from CLOUD_PATHS");
            }
        }
    }

    public function test_the_mode_and_status_names_have_one_owner(): void
    {
        $cache = \App\Services\Edge\EdgeReturnableSaleCacheService::class;
        $projection = \App\Services\Edge\EdgeReturnableSaleProjectionService::class;
        $this->assertSame($cache::MODE_FULL, $projection::MODE_FULL);
        $this->assertSame($cache::MODE_DELTA, $projection::MODE_DELTA);
        $this->assertSame($cache::RETURNABLE_STATUSES, $projection::RETURNABLE_STATUSES);
        $this->assertSame('delta', $cache::packageMode(['mode' => 'delta']));
        $this->assertSame('full', $cache::packageMode([]), 'a 0.9.0 Cloud sends no mode: full');
        $this->assertSame('full', $cache::packageMode(['mode' => 'something-else']));
    }

    /** @return array{0: string[], 1: array<string,string>} shipped app/ files, and FQCN => file of every app/ class left out */
    private function packageSplit(): array
    {
        $config = (array) config('edge.artifact');
        $config['include'] = ['app'];
        $config['tenant_migration_manifest'] = false;
        unset($config['vendor_source']);
        $shipped = (new EdgeArtifactBuilder($config))->plan(base_path());
        $shippedSet = array_flip($shipped);

        $leftOut = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path('app'), \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $file) {
            $rel = 'app/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen(base_path('app')))), '/');
            if (str_ends_with($rel, '.php') && ! isset($shippedSet[$rel])) {
                $leftOut['App\\' . str_replace('/', '\\', substr($rel, 4, -4))] = $rel;
            }
        }
        $this->assertNotEmpty($leftOut, 'the package leaves Cloud-only classes out');

        return [$shipped, $leftOut];
    }

    private function isEdgeApplianceCode(string $rel): bool
    {
        return str_contains($rel, '/Edge/') || str_starts_with(basename($rel), 'Edge');
    }

    /**
     * Left-out classes a file names in CODE (comments and strings ignored): a qualified name anywhere, or a short name
     * that resolves to the class through the file's own namespace or a `use` import.
     *
     * @param  array<string,string>  $leftOut
     * @return string[]
     */
    private function namedClasses(string $rel, array $leftOut): array
    {
        $tokens = token_get_all((string) file_get_contents(base_path($rel)));
        $namespace = '';
        $qualified = [];
        $identifiers = [];
        $imports = [];
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $t = $tokens[$i];
            if (! is_array($t)) {
                continue;
            }
            if ($t[0] === T_NAMESPACE) {
                for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++) {
                }
                if (is_array($tokens[$j] ?? null) && in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_STRING], true)) {
                    $namespace = $tokens[$j][1];
                }

                continue;
            }
            if ($t[0] === T_USE) {
                for ($j = $i + 1; $j < $count && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE; $j++) {
                }
                if (is_array($tokens[$j] ?? null) && in_array($tokens[$j][0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $fq = ltrim($tokens[$j][1], '\\');
                    $imports[substr($fq, strrpos($fq, '\\') + 1)] = $fq;
                }
            }
            if (in_array($t[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                $qualified[ltrim($t[1], '\\')] = true;
            } elseif ($t[0] === T_STRING) {
                $identifiers[$t[1]] = true;
            }
        }

        $named = [];
        foreach ($leftOut as $fq => $_) {
            $short = substr($fq, strrpos($fq, '\\') + 1);
            $ns = substr($fq, 0, strrpos($fq, '\\'));
            if (isset($qualified[$fq])
                || (isset($identifiers[$short]) && ($ns === $namespace || ($imports[$short] ?? null) === $fq))) {
                $named[] = $fq;
            }
        }

        return $named;
    }
}
