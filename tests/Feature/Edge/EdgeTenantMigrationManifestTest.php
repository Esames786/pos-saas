<?php

namespace Tests\Feature\Edge;

use App\Services\Edge\EdgeArtifactBuilder;
use App\Services\Edge\EdgePackageBuilder;
use App\Services\Edge\EdgeTenantMigrationManifest;
use App\Services\Edge\EdgeUpdatePackageService;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

/**
 * OWNER DECISION D7 — CI GATE for the Edge tenant-migration manifest.
 *
 * Proves, on the real tree: the manifest loads and validates; EVERY tenant migration file has an entry with the
 * owner's ten fields; every entry points to an existing file or is marked "pending merge from canonical <hash>"
 * (and the marker is rejected once the file exists); no CLOUD_ONLY migration is in the artifact plan while the manifest
 * itself ships; every EDGE_REQUIRED / EDGE_SCHEMA_SAFE migration names an upgrade test that exists; destructive /
 * data-rewrite migrations carry OWNER_REVIEW_REQUIRED. Plus the mechanics on synthetic trees: unclassified = refused
 * artifact plan (RELEASE BLOCKER), CLOUD_ONLY = excluded, package audit flags both, plan decisions + stable hash.
 */
class EdgeTenantMigrationManifestTest extends TestCase
{
    private static ?array $plan = null;

    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $d) {
            $this->rrmdir($d);
        }
        parent::tearDown();
    }

    /** The REAL manifest file — never the test grant the base TestCase installs. */
    private function manifest(): EdgeTenantMigrationManifest
    {
        return EdgeTenantMigrationManifest::load(base_path(), ignoreTestOverride: true);
    }

    /** @return array<string,true> artifact-relative paths of the real plan (computed once — it walks vendor) */
    private function artifactPlan(): array
    {
        return self::$plan ??= array_flip(EdgeArtifactBuilder::fromConfig()->plan(base_path()));
    }

    private function tenantMigrationNames(): array
    {
        $names = array_map(fn ($f) => basename($f, '.php'), glob(base_path('database/migrations/tenant/*.php')) ?: []);
        sort($names);

        return $names;
    }

    // ── the real manifest ────────────────────────────────────────────────────

    public function test_the_manifest_loads_and_validates_with_no_structural_problems(): void
    {
        $data = include base_path(EdgeTenantMigrationManifest::FILE);
        $this->assertSame([], EdgeTenantMigrationManifest::problems($data), 'the manifest must validate (every field, every enum)');
        $m = $this->manifest();
        $this->assertMatchesRegularExpression('/^edge-tenant-migration-manifest@\d{4}-\d{2}-\d{2}\.\d+$/', $m->version());
        $this->assertSame('database/migrations/tenant', $m->meta()['governs']);
    }

    public function test_every_tenant_migration_file_in_the_tree_has_a_manifest_entry_with_all_ten_fields(): void
    {
        $m = $this->manifest();
        $missing = [];
        foreach ($this->tenantMigrationNames() as $name) {
            $entry = $m->entry($name);
            if ($entry === null) {
                $missing[] = $name;
                continue;
            }
            foreach (EdgeTenantMigrationManifest::FIELDS as $field) {
                $this->assertArrayHasKey($field, $entry, "{$name} lacks {$field}");
            }
            $this->assertContains($entry['CLASSIFICATION'], EdgeTenantMigrationManifest::CLASSES, $name);
        }
        $this->assertSame([], $missing, 'UNCLASSIFIED tenant migration(s) = RELEASE BLOCKER: ' . implode(', ', $missing));
        $this->assertGreaterThanOrEqual(173, count($this->tenantMigrationNames()));
    }

    public function test_every_manifest_entry_points_to_an_existing_file_or_is_marked_pending_merge_and_the_marker_is_dropped_once_the_file_lands(): void
    {
        $m = $this->manifest();
        $present = array_flip($this->tenantMigrationNames());
        $stale = $unknown = [];
        foreach ($m->entries() as $name => $entry) {
            $pending = $m->pendingMergeFrom($name);
            if (isset($present[$name])) {
                if ($pending !== null) {
                    $stale[] = "{$name} (file present but still PENDING_MERGE_FROM {$pending})";
                }
            } elseif ($pending === null) {
                $unknown[] = $name;
            }
        }
        $this->assertSame([], $stale, 'drop the PENDING_MERGE_FROM marker once the canonical merge lands the file: ' . implode(', ', $stale));
        $this->assertSame([], $unknown, 'manifest entries without a file and without a pending-merge marker: ' . implode(', ', $unknown));
    }

    public function test_the_pending_canonical_set_is_exactly_the_33_migrations_the_merge_brings(): void
    {
        $m = $this->manifest();
        $pending = array_filter(array_keys($m->entries()), fn ($n) => $m->pendingMergeFrom($n) !== null && ! is_file(base_path("database/migrations/tenant/{$n}.php")));
        $this->assertLessThanOrEqual(33, count($pending), 'pending entries shrink as canonical files land; never grow without a new reconciliation');
        foreach ($pending as $n) {
            $this->assertSame('99e9365', $m->pendingMergeFrom($n), $n);
        }
    }

    public function test_no_cloud_only_migration_is_in_the_artifact_plan_and_the_manifest_itself_ships(): void
    {
        $m = $this->manifest();
        $plan = $this->artifactPlan();
        $this->assertArrayHasKey(EdgeTenantMigrationManifest::FILE, $plan, 'the manifest must ship with the appliance (the new runtime enforces it)');
        foreach ($m->packageExcludedPaths() as $rel) {
            $this->assertArrayNotHasKey($rel, $plan, "CLOUD_ONLY migration must not ship: {$rel}");
        }
        foreach ($this->tenantMigrationNames() as $name) {
            $rel = "database/migrations/tenant/{$name}.php";
            if ($m->classification($name) === EdgeTenantMigrationManifest::CLOUD_ONLY) {
                $this->assertArrayNotHasKey($rel, $plan, $rel);
            } else {
                $this->assertArrayHasKey($rel, $plan, "SHIP_AND_RUN migration missing from the artifact plan: {$rel}");
            }
        }
        // The REAL manifest reports exactly the owner approvals still pending (fail-closed gate, 16 Nov 2026) — never an unclassified or CLOUD_ONLY file.
        $problems = $m->artifactProblems(array_keys($plan));
        $this->assertSame([], array_values(array_filter($problems, fn ($p) => ! str_starts_with($p, 'OWNER_APPROVAL_PENDING'))));
        $this->assertSame($m->ownerApprovalPending(), array_values(array_map(fn ($p) => substr($p, strrpos($p, ': ') + 2), $problems)));
    }

    public function test_every_shipped_migration_names_an_upgrade_test_that_exists_and_cloud_only_names_none(): void
    {
        $m = $this->manifest();
        foreach ($m->entries() as $name => $entry) {
            if ($entry['CLASSIFICATION'] === EdgeTenantMigrationManifest::CLOUD_ONLY) {
                $this->assertSame('n/a: CLOUD_ONLY', $entry['UPGRADE_TEST'], $name);
                $this->assertSame(EdgeTenantMigrationManifest::PACKAGE_EXCLUDE, $entry['PACKAGE_DECISION'], $name);
                continue;
            }
            $this->assertSame(EdgeTenantMigrationManifest::PACKAGE_SHIP_AND_RUN, $entry['PACKAGE_DECISION'], $name);
            foreach ((array) $entry['UPGRADE_TEST'] as $ref) {
                [$class, $method] = array_pad(explode('::', $ref, 2), 2, null);
                $this->assertTrue(class_exists($class), "{$name}: upgrade test class {$class} does not exist");
                if ($method !== null) {
                    $this->assertTrue(method_exists($class, $method), "{$name}: upgrade test {$class}::{$method} does not exist");
                }
            }
        }
    }

    public function test_destructive_or_data_rewrite_migrations_carry_owner_review_required(): void
    {
        $m = $this->manifest();
        foreach ($m->entries() as $name => $entry) {
            if ($entry['ADDITIVE_ONLY'] === false || $entry['DATA_REWRITE'] === true) {
                $this->assertTrue($entry['OWNER_REVIEW_REQUIRED'] ?? false, "{$name} is destructive/rewrites data and must be OWNER_REVIEW_REQUIRED");
            }
        }
        $this->assertNotEmpty($m->ownerReviewRequired());
        // The loader itself refuses a destructive entry without the flag.
        $bad = ['manifest_version' => 'x@2026-01-01.1', 'migrations' => ['2026_01_01_000001_probe' => $this->entry('2026_01_01_000001_probe', EdgeTenantMigrationManifest::EDGE_REQUIRED, ['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => false])]];
        $this->assertNotEmpty(array_filter(EdgeTenantMigrationManifest::problems($bad), fn ($p) => str_contains($p, 'OWNER_REVIEW_REQUIRED')));
    }

    public function test_cloud_only_entries_never_pull_a_cloud_only_class_into_the_package_and_shipped_entries_depend_on_none(): void
    {
        $m = $this->manifest();
        foreach ($m->entries() as $name => $entry) {
            $dep = (string) $entry['CLOUD_ONLY_CLASS_DEPENDENCY'];
            if ($entry['CLASSIFICATION'] !== EdgeTenantMigrationManifest::CLOUD_ONLY && $dep !== 'none') {
                // The only allowed non-none dependency of a SHIPPED migration is the kept catering preset seeder (P5).
                $this->assertStringContainsString('CateringServiceTimePresetSeeder', $dep, "{$name}: a shipped migration may not depend on a Cloud-only class");
                $this->assertArrayHasKey('database/seeders/Tenant/CateringServiceTimePresetSeeder.php', $this->artifactPlan());
            }
        }
        $this->assertStringContainsString('AreaLocator', $m->entry('2026_10_16_000006_create_delivery_zone_places_table')['CLOUD_ONLY_CLASS_DEPENDENCY']);
        $this->assertArrayNotHasKey('app/Services/OnlineOrdering/AreaLocator.php', array_filter($this->artifactPlan(), fn ($v, $k) => str_contains($k, 'OnlineOrdering/AreaLocator'), ARRAY_FILTER_USE_BOTH));
    }

    public function test_the_counts_per_class_match_the_report(): void
    {
        $m = $this->manifest();
        $counts = $m->counts();
        // CANONICAL MERGE (D8, 20 Oct 2026): tree (173) + canonical 99e9365 (33) + canonical after 99e9365 classified as the merge
        // landed them (3 in chunk 11: send_trigger CLOUD_ONLY, product_pack_units + purchase_discounts EDGE_REQUIRED).
        // chunk 12: + add_sale_line_batch (EDGE_REQUIRED).
        // chunk 13: + add_bill_barcode_toggle (EDGE_REQUIRED).
        // chunk 14: + add_refund_shift_to_sales_returns (EDGE_REQUIRED).
        // CANONICAL_RELEASE_FREEZE 025728d8 (22 Oct 2026): + restocked, ask_prescription, return_without_bill_schema (EDGE_REQUIRED ×3).
        // POST_FREEZE_EXCEPTION 59787ff6 (22 Oct 2026): + add_updated_by_to_categories (EDGE_REQUIRED).
        // REFUND-SHIFT-H1 (owner decision H1, 22 Oct 2026): + add_processing_shift_uuid_to_sales_returns (EDGE_REQUIRED).
        // CANONICAL REHEARSAL (Agent B, 30 Oct 2026) chunk 1 (canonical 59787ff6 range): + submission_key sales_returns (EDGE_REQUIRED),
        // submission_key purchase_returns (EDGE_SCHEMA_SAFE), purchase_bill_return_nettings (CLOUD_ONLY), expensed_to_cost ENUM (EDGE_REQUIRED).
        // chunk 2 (ed9a8431 VOID-PURGE): + purged_entries tables (EDGE_SCHEMA_SAFE by Agent B; Phase E R-2 -> CLOUD_ONLY on Edge-code evidence).
        // chunk 3 (4b745532 UNIFIED-W3W4): + decimal_pack_sizes (EDGE_REQUIRED, owner review), sale_line_entered_unit (EDGE_REQUIRED), goods_receipts submission_key (CLOUD_ONLY).
        // chunk 5 (567a7752 SUPPLIER-CREDIT-CLARITY-1): + supplier_credit_moves (CLOUD_ONLY).
        // chunk 8 (073238de WEB-PICKUP-SWITCH-1): + web_settings.pickup_enabled (CLOUD_ONLY).
        // chunks 9-11 (15 Nov 2026, canonical 073238de..5c74107f): + order_note toggle + default_off, deal_heading toggle, customer_font_size (EDGE_REQUIRED ×4);
        // supplier_ledgers.entry_date, goods_receipt_revisions, purchase_bill voidable (ENUM, owner review), deal_split columns (EDGE_SCHEMA_SAFE ×4);
        // delivery_place_sightings, print_prepares (CLOUD_ONLY ×2).
        // EDGE 0.9 stream C (21 Nov 2026): + add_edge_auto_takeover_to_branches (CLOUD_ONLY — the setting reaches the appliance in the payload).
        // KOT-CANCEL-CROSS-1 (28 Nov 2026): + add_kot_cancel_cross_and_line_sizes (EDGE_SCHEMA_SAFE until 15 Dec 2026, then EDGE_REQUIRED — replicated).
        // EDGE 0.9.1 self-heal K1/K2 (10 Dec 2026): + add_health_and_detach_to_edge_branch_authority_leases (CLOUD_ONLY — the appliance learns "detached" from the heartbeat response).
        // EDGE 0.9.1 W8 (10 Dec 2026): + add_edge_alert_state_and_branch_alert_emails (CLOUD_ONLY — the email alert is a Cloud command).
        $this->assertSame(243, array_sum($counts), 'tree (173) + canonical pending (33) + post-99e9365 (6) + 025728d8 (3) + 59787ff6 exception (1) + H1 (1) + rehearsal chunks 1–8 (10) + chunks 9–11 (10) + Edge 0.9 auto-takeover (1) + KOT-CANCEL-CROSS-1 (1) + Edge 0.9.1 lease health/detach (1) + Edge 0.9.1 alert (1) + ORDER-DAY-NO-1 (1) + ITEM-NOTE-1 (1)');
        // ORDER-DAY-NO-1 (10 Dec 2026): + add_order_day_numbers (EDGE_SCHEMA_SAFE — carried; the appliance gives no number and is not sent the switch).
        $this->assertSame(EdgeTenantMigrationManifest::EDGE_SCHEMA_SAFE, $m->classification('2026_12_10_000001_add_order_day_numbers'),
            'carried by the appliance; the bootstrap column list must not name show_day_no until every paired appliance has it');
        // ITEM-NOTE-1 (15 Dec 2026): + add_item_note_toggle (EDGE_SCHEMA_SAFE — carried; the appliance is not sent the switch).
        $this->assertSame(EdgeTenantMigrationManifest::EDGE_SCHEMA_SAFE, $m->classification('2026_12_15_000001_add_item_note_toggle'),
            'carried by the appliance; the bootstrap column list must not name show_item_note until every paired appliance has it');
        // EDGE-COPY-BRANCH-SETTINGS-1 (15 Dec 2026): every paired appliance runs 0.9.3, which carries it — replicated now.
        $this->assertSame(EdgeTenantMigrationManifest::EDGE_REQUIRED, $m->classification('2026_11_28_000001_add_kot_cancel_cross_and_line_sizes'),
            'the KOT cancel cross + order-type / TABLE sizes replicate to the Branch Server like the other layout switches');
        $this->assertSame(34, $counts[EdgeTenantMigrationManifest::CLOUD_ONLY]);
        $this->assertSame(4, count(array_filter(['2026_11_02_000001_add_order_note_toggle', '2026_11_02_000002_order_note_toggle_default_off', '2026_11_11_000001_add_deal_heading_toggle', '2026_11_14_000001_add_customer_font_size_to_receipt_layouts'], fn ($n) => $m->classification($n) === EdgeTenantMigrationManifest::EDGE_REQUIRED)), 'the replicated receipt layout columns are EDGE_REQUIRED');
        $this->assertTrue($m->entry('2026_11_03_000003_let_a_purchase_bill_be_voided')['OWNER_REVIEW_REQUIRED'], 'ENUM MODIFY keeps owner review (owner, 15 Nov 2026)');
        $this->assertTrue($m->entry('2026_11_02_000002_order_note_toggle_default_off')['OWNER_REVIEW_REQUIRED'], 'a data rewrite keeps owner review (owner, 15 Nov 2026)');
        $this->assertSame(EdgeTenantMigrationManifest::CLOUD_ONLY, $m->classification('2026_10_22_000001_create_purged_entries_tables'), 'Phase E R-2: the purge tables are a Cloud back-office feature');
        $baselineCloudOnly = array_filter($m->entries(), fn ($e) => ($e['BASELINE'] ?? false) && $e['CLASSIFICATION'] === EdgeTenantMigrationManifest::CLOUD_ONLY);
        $this->assertSame([], array_keys($baselineCloudOnly), 'baseline rule: no 0.7.0 migration is CLOUD_ONLY in this manifest version');
    }

    // ── plan decisions + hash ────────────────────────────────────────────────

    public function test_the_plan_runs_classified_skips_cloud_only_and_blocks_unclassified_with_a_stable_hash(): void
    {
        $m = $this->manifest();
        $required = $m->ofClass(EdgeTenantMigrationManifest::EDGE_REQUIRED)[0];
        $cloudOnly = $m->ofClass(EdgeTenantMigrationManifest::CLOUD_ONLY)[0];
        $plan = $m->plan(['tenant' => [$cloudOnly, $required, '2026_12_31_000001_unclassified_probe'], 'edge' => ['2026_12_31_000002_edge_probe']]);

        $this->assertSame(EdgeTenantMigrationManifest::PLAN_FORMAT, $plan['format']);
        $this->assertSame([$required, '2026_12_31_000002_edge_probe'], $plan['run']);
        $this->assertSame([$cloudOnly], $plan['skip']);
        $this->assertSame(['2026_12_31_000001_unclassified_probe'], $plan['blockers']);
        $this->assertSame(EdgeTenantMigrationManifest::VERDICT_RELEASE_BLOCKER, $plan['verdict']);
        $byName = array_column($plan['entries'], null, 'migration');
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_SKIP_CLOUD_ONLY, $byName[$cloudOnly]['decision']);
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_ABORT_UNCLASSIFIED, $byName['2026_12_31_000001_unclassified_probe']['decision']);
        $this->assertSame(EdgeTenantMigrationManifest::UNCLASSIFIED, $byName['2026_12_31_000001_unclassified_probe']['classification']);
        $this->assertSame(EdgeTenantMigrationManifest::EDGE_OWNED, $byName['2026_12_31_000002_edge_probe']['classification']);
        $this->assertSame(['migration', 'group', 'classification', 'decision', 'tables', 'owner_review_required', 'owner_approval', 'edge_substitute'], array_keys($plan['entries'][0]), 'stable entry shape');

        // Deterministic: order-independent input, same hash; any change in the set changes the hash; empty plan hashes too.
        $again = $m->plan(['tenant' => [$required, '2026_12_31_000001_unclassified_probe', $cloudOnly], 'edge' => ['2026_12_31_000002_edge_probe']]);
        $this->assertSame($plan['plan_hash'], $again['plan_hash']);
        $this->assertStringStartsWith('sha256:', $plan['plan_hash']);
        $this->assertNotSame($plan['plan_hash'], $m->plan(['tenant' => [$required], 'edge' => []])['plan_hash']);
        $this->assertSame(EdgeTenantMigrationManifest::VERDICT_OK, $m->plan(['tenant' => [], 'edge' => []])['verdict']);
        $this->assertSame($m->plan(['tenant' => [], 'edge' => []])['plan_hash'], EdgeTenantMigrationManifest::planHash([]));
    }

    // ── OWNER DECISION 16 Nov 2026 (item 5): explicit, migration-specific approvals — fail closed ─────────────

    public function test_every_shipped_owner_review_entry_carries_an_explicit_approval_and_the_16_nov_decisions_are_recorded(): void
    {
        $m = $this->manifest();
        foreach ($m->ownerReviewRequired() as $name) {
            if ($m->classification($name) === EdgeTenantMigrationManifest::CLOUD_ONLY) {
                $this->assertNull($m->ownerApproval($name), "{$name}: CLOUD_ONLY is never executed and carries no approval");
                continue;
            }
            $approval = $m->ownerApproval($name);
            $this->assertIsString($approval, "{$name}: an OWNER_REVIEW_REQUIRED migration must state its approval (or PENDING)");
            $this->assertTrue(EdgeTenantMigrationManifest::approvalIsPending($approval) || preg_match(EdgeTenantMigrationManifest::OWNER_APPROVAL_PATTERN, $approval) === 1, "{$name}: {$approval}");
            if ($m->entry($name)['BASELINE'] ?? false) {
                $this->assertStringStartsWith('release:0.7.0-edge', $approval, "{$name}: a baseline migration was executed by the 0.7.0 release");
            }
        }
        // The owner's 16 Nov 2026 decisions, in effect:
        $this->assertStringStartsWith('owner-decision:2026-11-16', $m->ownerApproval('2026_10_23_000001_decimal_pack_sizes'), 'R-1 decimal_pack_sizes APPROVED');
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_RUN, $m->decisionFor('2026_10_23_000001_decimal_pack_sizes'));
        $this->assertStringStartsWith('owner-decision:2026-11-16', $m->ownerApproval('2026_11_03_000003_let_a_purchase_bill_be_voided'), "purchase_bills ENUM 'voided' APPROVED (forward-only)");
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_RUN, $m->decisionFor('2026_11_03_000003_let_a_purchase_bill_be_voided'));
        // order_note default-off: the existing-row rewrite is NOT approved — the canonical body is never the Edge decision.
        $note = '2026_11_02_000002_order_note_toggle_default_off';
        $this->assertSame(EdgeTenantMigrationManifest::EXECUTION_SUBSTITUTE, $m->executionMode($note));
        $this->assertSame(\App\Services\Edge\MigrationSubstitutes\OrderNoteToggleDefaultOnly::class, $m->substituteFor($note));
        $this->assertNotSame(EdgeTenantMigrationManifest::DECISION_RUN, $m->decisionFor($note), 'the canonical rewrite body must never run on an appliance');
        $this->assertContains($m->decisionFor($note), [EdgeTenantMigrationManifest::DECISION_ABORT_OWNER_APPROVAL_PENDING, EdgeTenantMigrationManifest::DECISION_RUN_EDGE_SUBSTITUTE]);
        // Owner approval 16 Nov 2026 (night): "Edge default-only substitute approved; preserve existing operator values" — exact value, nothing pending.
        $this->assertSame('owner-decision:2026-11-16 Edge default-only substitute approved; preserve existing operator values', $m->ownerApproval($note));
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_RUN_EDGE_SUBSTITUTE, $m->decisionFor($note));
        $this->assertSame([], $m->ownerApprovalPending(), 'no owner approval pending in the real manifest (0.8.3 build gate)');
    }

    public function test_a_pending_owner_approval_blocks_the_plan_while_an_explicit_approval_runs_and_a_substitute_runs_as_substitute(): void
    {
        $probe = '2026_12_31_000002_edge_owner_review_probe';
        $sub = \Tests\MySql\Support\EdgeGateProbeSubstitute::MIGRATION;
        $make = fn (array $probeOverrides, array $subOverrides = []) => EdgeTenantMigrationManifest::fromArray(['manifest_version' => 'x@2026-01-01.1', 'migrations' => [
            $probe => $this->entry($probe, EdgeTenantMigrationManifest::EDGE_REQUIRED, ['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true] + $probeOverrides),
            $sub => $this->entry($sub, EdgeTenantMigrationManifest::EDGE_SCHEMA_SAFE, ['DATA_REWRITE' => true, 'OWNER_REVIEW_REQUIRED' => true, 'EDGE_EXECUTION' => 'SUBSTITUTE', 'EDGE_SUBSTITUTE' => \Tests\MySql\Support\EdgeGateProbeSubstitute::class] + $subOverrides),
        ]]);

        $m = $make(['OWNER_APPROVAL' => 'PENDING awaiting the owner'], ['OWNER_APPROVAL' => 'PENDING']);
        $this->assertSame([$probe, $sub], $m->ownerApprovalPending());
        $plan = $m->plan(['tenant' => [$probe, $sub], 'edge' => []]);
        $this->assertSame([$probe, $sub], $plan['blockers']);
        $this->assertSame([], $plan['run']);
        $this->assertSame([], $plan['substitute']);
        $this->assertSame(EdgeTenantMigrationManifest::VERDICT_RELEASE_BLOCKER, $plan['verdict']);
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_ABORT_OWNER_APPROVAL_PENDING, $plan['blocker_reasons'][$probe]);
        $by = array_column($plan['entries'], null, 'migration');
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_ABORT_OWNER_APPROVAL_PENDING, $by[$probe]['decision']);
        $this->assertSame('PENDING awaiting the owner', $by[$probe]['owner_approval']);
        $this->assertStringContainsString('X_OWNER_APPROVAL_PENDING', EdgeTenantMigrationManifest::blockerMessage('X', $plan));
        $this->assertStringNotContainsString('UNCLASSIFIED', EdgeTenantMigrationManifest::blockerMessage('X', $plan));
        $this->assertNotEmpty(array_filter($m->artifactProblems(['database/migrations/tenant/' . $probe . '.php']), fn ($p) => str_starts_with($p, 'OWNER_APPROVAL_PENDING')));

        $m = $make(['OWNER_APPROVAL' => 'owner-decision:2026-11-16 approved'], ['OWNER_APPROVAL' => 'release:0.8.2-edge executed']);
        $this->assertSame([], $m->ownerApprovalPending());
        $plan = $m->plan(['tenant' => [$probe, $sub], 'edge' => []]);
        $this->assertSame([$probe], $plan['run']);
        $this->assertSame([$sub], $plan['substitute'], 'a substitute never reaches the migrator run list');
        $this->assertSame([], $plan['blockers']);
        $this->assertSame(EdgeTenantMigrationManifest::VERDICT_OK, $plan['verdict']);
        $by = array_column($plan['entries'], null, 'migration');
        $this->assertSame(EdgeTenantMigrationManifest::DECISION_RUN_EDGE_SUBSTITUTE, $by[$sub]['decision']);
        $this->assertSame(\Tests\MySql\Support\EdgeGateProbeSubstitute::class, $by[$sub]['edge_substitute']);
        $this->assertNull($by[$probe]['edge_substitute']);
        $this->assertSame([], $m->artifactProblems(['database/migrations/tenant/' . $probe . '.php', 'database/migrations/tenant/' . $sub . '.php']));
        // the decision is part of the hashed plan: approving / substituting changes the plan hash
        $this->assertNotSame($plan['plan_hash'], $make(['OWNER_APPROVAL' => 'PENDING'], ['OWNER_APPROVAL' => 'PENDING'])->plan(['tenant' => [$probe, $sub], 'edge' => []])['plan_hash']);
        // the test grant marks itself as such and never counts as an owner approval
        $granted = $make(['OWNER_APPROVAL' => 'PENDING'], ['OWNER_APPROVAL' => 'PENDING'])->withOwnerApprovalsGrantedForTests();
        $this->assertSame([], $granted->ownerApprovalPending());
        $this->assertStringContainsString('TEST-ONLY', $granted->ownerApproval($probe));
        $this->assertStringContainsString('+test-approvals', $granted->version());
    }

    public function test_the_loader_rejects_a_missing_malformed_or_misplaced_approval_and_a_wrong_substitute(): void
    {
        $base = ['manifest_version' => 'x@2026-01-01.1'];
        $probe = '2026_01_01_000001_probe';
        $problems = fn (array $overrides, string $class = EdgeTenantMigrationManifest::EDGE_REQUIRED) => EdgeTenantMigrationManifest::problems($base + ['migrations' => [$probe => $this->entry($probe, $class, $overrides)]]);
        $has = fn (array $p, string $needle) => array_filter($p, fn ($x) => str_contains($x, $needle)) !== [];

        $this->assertTrue($has($problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true]), 'OWNER_APPROVAL'), 'review-required without any approval statement');
        $this->assertTrue($has($problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => true]), 'OWNER_APPROVAL'), 'a bare boolean is not an explicit approval');
        $this->assertTrue($has($problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'approved by someone']), 'OWNER_APPROVAL'), 'free text is not an approval');
        $this->assertTrue($has($problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'owner-decision:16-11-2026']), 'OWNER_APPROVAL'), 'the date must be ISO');
        $this->assertTrue($has($problems(['OWNER_APPROVAL' => 'owner-decision:2026-11-16']), 'OWNER_APPROVAL'), 'an approval on a non-review entry is misplaced');
        $this->assertTrue($has($problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'x'], EdgeTenantMigrationManifest::CLOUD_ONLY), 'OWNER_APPROVAL'), 'CLOUD_ONLY never executes — no approval');
        $this->assertSame([], $problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'PENDING']));
        $this->assertSame([], $problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'release:0.7.0-edge baseline']));
        $this->assertSame([], $problems(['ADDITIVE_ONLY' => false, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'owner-decision:2026-11-16 R-1']));

        $this->assertTrue($has($problems(['EDGE_EXECUTION' => 'MAYBE']), 'EDGE_EXECUTION'));
        $this->assertTrue($has($problems(['EDGE_EXECUTION' => 'SUBSTITUTE']), 'EDGE_SUBSTITUTE'), 'SUBSTITUTE needs the class');
        $this->assertTrue($has($problems(['EDGE_EXECUTION' => 'SUBSTITUTE', 'EDGE_SUBSTITUTE' => 'App\\Nope\\Missing']), 'EDGE_SUBSTITUTE'));
        $this->assertTrue($has($problems(['EDGE_EXECUTION' => 'SUBSTITUTE', 'EDGE_SUBSTITUTE' => \Tests\MySql\Support\EdgeGateProbeSubstitute::class]), 'written for'), 'the substitute must be written for this exact migration');
        $this->assertTrue($has($problems(['EDGE_SUBSTITUTE' => \Tests\MySql\Support\EdgeGateProbeSubstitute::class]), 'EDGE_EXECUTION'), 'a class without the SUBSTITUTE mode');
        $this->assertTrue($has($problems(['EDGE_EXECUTION' => 'SUBSTITUTE', 'EDGE_SUBSTITUTE' => \Tests\MySql\Support\EdgeGateProbeSubstitute::class], EdgeTenantMigrationManifest::CLOUD_ONLY), 'CLOUD_ONLY'));
    }

    public function test_the_artifact_builder_refuses_a_tree_with_an_owner_approval_pending_migration_and_so_does_the_real_tree_while_one_is_pending(): void
    {
        $root = $this->syntheticTree(['2026_01_01_000001_probe_a', '2026_01_01_000002_probe_b']);
        $builder = new EdgeArtifactBuilder(['include' => ['database/migrations'], 'exclude' => [], 'forbidden' => []]);
        $this->writeManifest($root, [
            '2026_01_01_000001_probe_a' => $this->entry('2026_01_01_000001_probe_a', EdgeTenantMigrationManifest::EDGE_REQUIRED),
            '2026_01_01_000002_probe_b' => $this->entry('2026_01_01_000002_probe_b', EdgeTenantMigrationManifest::EDGE_REQUIRED, ['DATA_REWRITE' => true, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'PENDING']),
        ]);
        try {
            $builder->plan($root);
            $this->fail('an owner-approval-pending tenant migration must refuse the artifact plan');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ARTIFACT_OWNER_APPROVAL_PENDING_TENANT_MIGRATION', $e->getMessage());
            $this->assertStringContainsString('probe_b', $e->getMessage());
        }
        $this->writeManifest($root, [
            '2026_01_01_000001_probe_a' => $this->entry('2026_01_01_000001_probe_a', EdgeTenantMigrationManifest::EDGE_REQUIRED),
            '2026_01_01_000002_probe_b' => $this->entry('2026_01_01_000002_probe_b', EdgeTenantMigrationManifest::EDGE_REQUIRED, ['DATA_REWRITE' => true, 'OWNER_REVIEW_REQUIRED' => true, 'OWNER_APPROVAL' => 'owner-decision:2026-11-16 approved']),
        ]);
        $this->assertContains('database/migrations/tenant/2026_01_01_000002_probe_b.php', $builder->plan($root));

        // The REAL tree, without the test grant: buildable exactly when no approval is pending (fail closed, item 5).
        EdgeTenantMigrationManifest::overrideForTests(null);
        $pending = $this->manifest()->ownerApprovalPending();
        try {
            EdgeArtifactBuilder::fromConfig()->plan(base_path());
            $this->assertSame([], $pending, 'the real tree built an artifact plan although an owner approval is pending');
        } catch (RuntimeException $e) {
            $this->assertNotSame([], $pending, 'the real tree refused although nothing is pending: ' . $e->getMessage());
            $this->assertStringContainsString('ARTIFACT_OWNER_APPROVAL_PENDING_TENANT_MIGRATION', $e->getMessage());
            foreach ($pending as $name) {
                $this->assertStringContainsString($name, $e->getMessage());
            }
        }
    }

    // ── artifact builder + package audit mechanics on synthetic trees ─────────

    public function test_the_artifact_builder_refuses_a_tree_whose_tenant_migration_is_unclassified_and_excludes_cloud_only(): void
    {
        $root = $this->syntheticTree(['2026_01_01_000001_probe_a', '2026_01_01_000002_probe_b', '2026_01_01_000003_probe_c']);
        $builder = new EdgeArtifactBuilder(['include' => ['database/migrations'], 'exclude' => [], 'forbidden' => []]);

        // no manifest at all → refused
        try {
            $builder->plan($root);
            $this->fail('a tree with tenant migrations and no manifest must be refused');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ARTIFACT_MIGRATION_MANIFEST_MISSING', $e->getMessage());
        }

        // manifest lacking probe_c → RELEASE BLOCKER
        $this->writeManifest($root, [
            '2026_01_01_000001_probe_a' => $this->entry('2026_01_01_000001_probe_a', EdgeTenantMigrationManifest::EDGE_REQUIRED),
            '2026_01_01_000002_probe_b' => $this->entry('2026_01_01_000002_probe_b', EdgeTenantMigrationManifest::CLOUD_ONLY),
        ]);
        try {
            $builder->plan($root);
            $this->fail('an unclassified tenant migration must refuse the artifact plan');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ARTIFACT_UNCLASSIFIED_TENANT_MIGRATION', $e->getMessage());
            $this->assertStringContainsString('probe_c', $e->getMessage());
        }

        // fully classified → CLOUD_ONLY dropped, the rest + the manifest ship
        $this->writeManifest($root, [
            '2026_01_01_000001_probe_a' => $this->entry('2026_01_01_000001_probe_a', EdgeTenantMigrationManifest::EDGE_REQUIRED),
            '2026_01_01_000002_probe_b' => $this->entry('2026_01_01_000002_probe_b', EdgeTenantMigrationManifest::CLOUD_ONLY),
            '2026_01_01_000003_probe_c' => $this->entry('2026_01_01_000003_probe_c', EdgeTenantMigrationManifest::EDGE_SCHEMA_SAFE),
        ]);
        $plan = $builder->plan($root);
        $this->assertContains('database/migrations/tenant/2026_01_01_000001_probe_a.php', $plan);
        $this->assertNotContains('database/migrations/tenant/2026_01_01_000002_probe_b.php', $plan, 'CLOUD_ONLY is excluded from the package');
        $this->assertContains('database/migrations/tenant/2026_01_01_000003_probe_c.php', $plan);
        $this->assertContains(EdgeTenantMigrationManifest::FILE, $plan);
        $this->assertContains('database/migrations/edge/2026_01_01_000001_edge_probe.php', $plan, 'edge migrations are not governed');
    }

    public function test_the_package_audit_flags_a_cloud_only_or_unclassified_tenant_migration_inside_a_package(): void
    {
        $pkg = $this->tmp();
        $m = $this->manifest();
        $cloudOnly = $m->ofClass(EdgeTenantMigrationManifest::CLOUD_ONLY)[0];
        mkdir($pkg . '/app/database/migrations/tenant', 0775, true);
        copy(base_path(EdgeTenantMigrationManifest::FILE), $pkg . '/app/' . EdgeTenantMigrationManifest::FILE);
        file_put_contents($pkg . '/app/database/migrations/tenant/' . $cloudOnly . '.php', '<?php // planted');
        file_put_contents($pkg . '/app/database/migrations/tenant/2026_12_31_000001_unclassified_probe.php', '<?php // planted');

        $packages = new EdgePackageBuilder(EdgeArtifactBuilder::fromConfig(), app(EdgeUpdatePackageService::class));
        $audit = $packages->audit($pkg);
        $this->assertFalse($audit['ok']);
        $this->assertSame(2, $audit['tenant_migrations_audited']);
        $this->assertCount(2, $audit['tenant_migration_problems']);
        $this->assertStringContainsString($cloudOnly, implode("\n", $audit['tenant_migration_problems']));
        $this->assertStringContainsString('UNCLASSIFIED', implode("\n", $audit['tenant_migration_problems']));

        // Without a manifest in the package the audit says so (RELEASE BLOCKER).
        unlink($pkg . '/app/' . EdgeTenantMigrationManifest::FILE);
        $this->assertStringContainsString('without', implode("\n", $packages->audit($pkg)['tenant_migration_problems']));
    }

    public function test_the_loader_rejects_ship_no_run_and_wrong_enums(): void
    {
        $base = ['manifest_version' => 'x@2026-01-01.1'];
        $p = EdgeTenantMigrationManifest::problems($base + ['migrations' => ['2026_01_01_000001_probe' => $this->entry('2026_01_01_000001_probe', EdgeTenantMigrationManifest::CLOUD_ONLY, ['PACKAGE_DECISION' => 'SHIP_AND_RUN'])]]);
        $this->assertNotEmpty(array_filter($p, fn ($x) => str_contains($x, 'EXCLUDE')));
        $p = EdgeTenantMigrationManifest::problems($base + ['migrations' => ['2026_01_01_000001_probe' => $this->entry('2026_01_01_000001_probe', 'SHIP_NO_RUN')]]);
        $this->assertNotEmpty(array_filter($p, fn ($x) => str_contains($x, 'CLASSIFICATION')));
        $p = EdgeTenantMigrationManifest::problems($base + ['migrations' => ['2026_01_01_000001_probe' => $this->entry('2026_01_01_000001_probe', EdgeTenantMigrationManifest::EDGE_REQUIRED, ['LOCK_RISK' => 'huge'])]]);
        $this->assertNotEmpty(array_filter($p, fn ($x) => str_contains($x, 'LOCK_RISK')));
        $entry = $this->entry('2026_01_01_000001_probe', EdgeTenantMigrationManifest::EDGE_REQUIRED);
        unset($entry['UPGRADE_TEST']);
        $p = EdgeTenantMigrationManifest::problems($base + ['migrations' => ['2026_01_01_000001_probe' => $entry]]);
        $this->assertNotEmpty(array_filter($p, fn ($x) => str_contains($x, 'UPGRADE_TEST missing')));
        $this->assertSame([], EdgeTenantMigrationManifest::problems($base + ['migrations' => ['2026_01_01_000001_probe' => $this->entry('2026_01_01_000001_probe', EdgeTenantMigrationManifest::EDGE_REQUIRED)]]));
    }

    // ── helpers ──────────────────────────────────────────────────────────────

    private function entry(string $name, string $class, array $overrides = []): array
    {
        $cloud = $class === EdgeTenantMigrationManifest::CLOUD_ONLY;

        return array_merge([
            'MIGRATION' => $name,
            'CLASSIFICATION' => $class,
            'TABLES_CHANGED' => ['probe'],
            'EDGE_CODE_REFERENCES' => ['none'],
            'ADDITIVE_ONLY' => true,
            'DATA_REWRITE' => false,
            'LOCK_RISK' => 'none',
            'CLOUD_ONLY_CLASS_DEPENDENCY' => 'none',
            'PACKAGE_DECISION' => $cloud ? EdgeTenantMigrationManifest::PACKAGE_EXCLUDE : EdgeTenantMigrationManifest::PACKAGE_SHIP_AND_RUN,
            'UPGRADE_TEST' => $cloud ? 'n/a: CLOUD_ONLY' : 'Tests\Feature\Edge\EdgeTenantMigrationManifestTest::test_the_manifest_loads_and_validates_with_no_structural_problems',
            'OWNER_REVIEW_REQUIRED' => false,
        ], $overrides);
    }

    private function syntheticTree(array $tenantNames): string
    {
        $root = $this->tmp();
        mkdir($root . '/database/migrations/tenant', 0775, true);
        mkdir($root . '/database/migrations/edge', 0775, true);
        foreach ($tenantNames as $n) {
            file_put_contents("{$root}/database/migrations/tenant/{$n}.php", '<?php // probe');
        }
        file_put_contents($root . '/database/migrations/edge/2026_01_01_000001_edge_probe.php', '<?php // probe');

        return $root;
    }

    private function writeManifest(string $root, array $migrations): void
    {
        file_put_contents($root . '/' . EdgeTenantMigrationManifest::FILE, '<?php return ' . var_export(['manifest_version' => 'x@2026-01-01.1', 'migrations' => $migrations], true) . ';');
    }

    private function tmp(): string
    {
        $d = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-mig-test-' . Str::lower(Str::random(8));
        mkdir($d, 0775, true);
        $this->tempDirs[] = $d;

        return $d;
    }

    private function rrmdir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $f) {
            if ($f === '.' || $f === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $f;
            is_dir($p) ? $this->rrmdir($p) : @unlink($p);
        }
        @rmdir($dir);
    }
}
