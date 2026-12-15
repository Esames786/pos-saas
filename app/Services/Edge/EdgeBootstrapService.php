<?php

namespace App\Services\Edge;

use App\Exceptions\EdgeBootstrapException;
use App\Models\Master\EdgeBootstrapSnapshot;
use App\Models\Master\EdgeBootstrapSnapshotSection;
use App\Models\Master\EdgeDevice;
use App\Models\Master\Tenant;
use App\Models\Tenant\Branch;
use App\Services\Tenancy\TenancyManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * BRANCH-BOOTSTRAP-SNAPSHOT-1 (+HARDEN-1/2) — build and serve a deterministic, immutable,
 * BRANCH-SCOPED bootstrap snapshot for a paired device.
 *
 * HARDEN-2 closes: (1/2) tenant device-limit + active-subscription re-checked in the ONE
 * contract; (3) source-change detection via a fresh LIVE revision read after the consistent
 * build (claim==txn==live); (4) role revision hashed as model_id:role_id pairs; (5) full
 * reference coherence (variants/barcodes/prices/combos/modifiers constrained to included
 * sets); (6) server verifies stored payload bytes before marking a section delivered; (7)
 * final contract re-check under lock before device-ready / snapshot-publish; (8) nullable
 * locked-model handling (controlled error, never TypeError).
 */
class EdgeBootstrapService
{
    // EDGE-CONFIG-REFRESH-1: bumped v4 -> v5. The wire contract materially changed — the manifest now
    // carries the Cloud-authoritative MONOTONIC config_revision plus config_schema_version (both part
    // of the manifest hash), so ONE package format serves the initial bootstrap AND every subsequent
    // config refresh. No real appliance consumes v4 yet (EDGE_FEATURE_ENABLED=false, none deployed),
    // so this is a clean forward bump, not a compat break.
    // v6: + promotions, promotion_targets, customers, customer_addresses (a v5 export lacks them and must be refused).
    // v7 (W6, 0.7.0-edge): + product_modifier_group, GLOBAL (branch_id NULL) modifier groups + their modifiers, modifiers
    // whose linked product is not POS-visible (the linked product ships as a bare config row), currencies +
    // currency_denominations (the shift-close count grid), every ACTIVE payment method (non-cash rows are DISPLAY-ONLY —
    // every Edge posting path and the sale envelope still accept cash only), and the tenant business name the appliance
    // persists (edge_local_meta.tenant_business_name). A v6 appliance cannot import a v7 export (exact-match importer) and
    // is classified software_update_required by EdgeCompatibilityService.
    // v8 (Phase 3 security, approver eligibility): users[] carries the Cloud-authoritative boolean `may_approve_pos`
    // (active manager PIN AND active user) which the Edge stores in the Edge-only users.may_approve_pos column; a v7
    // appliance has no such column, so a v8 package must be refused whole (SCHEMA_UNSUPPORTED / update_required)
    // instead of failing mid-import on an unknown column. Exact-match importer + applier, as for v6 → v7.
    public const SCHEMA_VERSION = 'edge-bootstrap-v8';


    // EDGE-CONFIG-REFRESH-1: the CONFIG payload contract (which sections exist, their column sets, and
    // the upsert/tombstone semantics the refresh applier applies). Versioned separately from the wire
    // envelope so the future compatibility contract can classify "package readable but config contract
    // newer than this build understands".
    public const CONFIG_SCHEMA_VERSION = 'edge-config-v1';
    public const TTL_HOURS      = 72;
    private const BUILD_WAIT_MS = 120;
    private const BUILD_WAITS   = 25;

    private const PHASE1_PAYMENT_TYPES  = ['cash'];
    private const OFFLINE_DELIVERY_TYPES = ['own', 'aggregator']; // AGGREGATOR-CUSTOMER-OPTIONAL parity needs the aggregator channels offline too

    /**
     * EDGE OFFLINE-READINESS FIX (24 Nov 2026) — the printer / restaurant-table columns the appliance RECEIVES (buildSections) and
     * the ONLY ones the config watermark hashes for those two tables (sourceRevision → configContentWatermark). Their other columns
     * are live operational state rewritten all day long and are NOT appliance configuration: printer health (last_seen_at,
     * last_error, last_ping_*: every print-agent heartbeat and every print job) and table occupancy / reservations.
     */
    private const PRINTER_SECTION_COLUMNS = ['id', 'branch_id', 'name', 'code', 'printer_type', 'print_role', 'supports_reminder', 'ip_address', 'port', 'paper_size', 'characters_per_line', 'is_default', 'is_active', 'agent_enabled'];
    private const RESTAURANT_TABLE_SECTION_COLUMNS = ['id', 'branch_id', 'restaurant_floor_id', 'table_no', 'name', 'capacity', 'status', 'sort_order'];

    /**
     * The bound branch row the appliance RECEIVES. The offline POS enforces the SAME branch rules as the Cloud only for what is
     * listed here — an unlisted column stays at its local column default (EDGE-COPY-BRANCH-SETTINGS-1, 15 Dec 2026: the return
     * and discount approval modes, hide-amounts and the delivery charge + lock were missing, so offline a return needed no
     * manager where the Cloud requires one and the Cloud then refused the synced return). The appliance applies the row with
     * a whole-row update (EdgeLocalConfigRefreshApplier::applyBranch), so a column is listed only once every paired appliance's
     * package carries its migration (these: 2026_08_11_000005, 2026_09_01_000001/000003 and older — every 0.9.x has them).
     */
    private const BRANCH_SECTION_COLUMNS = [
        'id', 'code', 'name', 'business_type', 'allow_negative_stock',
        'held_kot_cancellation_approval_mode', 'held_kot_line_cancellation_approval_mode',
        'timezone', 'tax_registration_no', 'is_tax_enabled', 'show_tax_number_on_invoice', 'receipt_footer',
        'address', 'phone', 'email', 'status',
        'manual_discount_approval_mode', 'sales_return_approval_mode', 'hide_amounts_from_operators',
        'default_delivery_charge', 'delivery_charge_locked',
    ];
    private const BRANCH_BOOLEAN_COLUMNS = ['allow_negative_stock', 'is_tax_enabled', 'show_tax_number_on_invoice', 'hide_amounts_from_operators', 'delivery_charge_locked'];

    /**
     * The receipt / KOT / reminder layout columns the appliance RECEIVES: the Edge print worker renders the canonical Blades from
     * THIS row, so every switch they read must replicate. PRINT-LAYOUT-ROWS-1 (canonical 468b9ef) row/time sizes and divider /
     * category toggles; KOT-ORDER-NOTE-1 (114413b9), KOT-DEAL-HEADING-1 (7230a7b3), RECEIPT-CUSTOMER-SIZE-1 (c8e333d9);
     * KOT-CANCEL-CROSS-1 (28 Nov 2026) show_cancel_cross / order_type_font_size / table_font_size — held back until every
     * paired appliance carried 2026_11_28_000001 (an 0.9.0 appliance lacked the columns and its refresh would have failed);
     * listed since EDGE-COPY-BRANCH-SETTINGS-1 (15 Dec 2026, every paired appliance on 0.9.3).
     * NOT listed yet: show_day_no (ORDER-DAY-NO-1 — the appliance gives no number, so the switch would print nothing more) and
     * show_item_note (ITEM-NOTE-1, 2026_12_15_000001 — no installed package carries the column: naming it fails the refresh).
     */
    private const RECEIPT_LAYOUT_SECTION_COLUMNS = [
        'id', 'branch_id', 'document_type', 'paper_size', 'show_logo', 'show_branch_name', 'show_branch_address', 'show_branch_phone', 'show_tax_number',
        'show_cashier_name', 'show_customer_name', 'show_table_info', 'show_order_no', 'show_order_time', 'show_updated_time', 'show_print_time', 'show_item_codes', 'show_payment_breakdown', 'header_text', 'footer_text', 'font_size', 'kot_font_size',
        'item_font_size', 'time_font_size', 'show_column_dividers', 'show_category_header',
        'show_order_note', 'show_deal_as_heading', 'customer_font_size',
        'show_cancel_cross', 'order_type_font_size', 'table_font_size',
        'is_active',
    ];

    public function __construct(
        private readonly OfflineEdgeEntitlementService $entitlement,
        private readonly TenancyManager $tenancy,
        private readonly EdgePairingService $pairing,   // device-limit reuse (single source of truth)
    ) {}

    /* ── shared security contract ────────────────────────────────────────── */

    /** Activate the tenant (caller MUST deactivate in finally) and run the full contract. */
    public function assertContract(EdgeDevice $device): array
    {
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }
        $this->tenancy->activate($tenant);
        return $this->checkContract($device, $tenant);
    }

    /**
     * Pure contract checks — assumes the tenant is ALREADY active (reusable under a lock).
     * @return array{0: Tenant, 1: Branch}
     */
    public function checkContract(EdgeDevice $device, Tenant $tenant): array
    {
        if ($device->isRevoked() || $device->active_slot !== EdgeDevice::ACTIVE_SLOT) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_REVOKED);
        }
        if (! in_array($device->status, [EdgeDevice::STATUS_PENDING_BOOTSTRAP, EdgeDevice::STATUS_READY], true)) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }

        // Still THE current active device for its tenant+branch.
        $current = EdgeDevice::active()->where('tenant_id', $device->tenant_id)->where('branch_id', $device->branch_id)->first();
        if (! $current || (int) $current->id !== (int) $device->id) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_REVOKED);
        }

        // Active subscription + offline_edge entitlement + rollout flag.
        if (! $this->entitlement->featureIsEnabled() || ! $this->entitlement->tenantHasOfflineEdgeAccess()) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }

        // HARDEN-2: tenant-wide licensed device limit (e.g. plan reduced 5→1 after pairing).
        if ($this->pairing->activeDeviceCount($tenant->id) > $this->pairing->deviceLimit($tenant)) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_LIMIT_REACHED);
        }

        $branch = Branch::find($device->branch_id);
        if (! $branch) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }
        // EDGE-CONFIG-REFRESH-1: an INITIAL bootstrap (device pending_bootstrap) still requires the
        // branch to be PENDING. A READY device is an already-bootstrapped appliance pulling a config
        // REFRESH — allowed while the branch stays in the Local-POS lifecycle (pending/active/closing),
        // never for a suspended/inactive branch.
        $allowedBranchStatuses = $device->status === EdgeDevice::STATUS_READY
            ? [Branch::STATUS_PENDING, Branch::STATUS_ACTIVE, Branch::STATUS_CLOSING]
            : [Branch::STATUS_PENDING];
        if (! in_array($branch->local_edge_status, $allowedBranchStatuses, true)) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::BRANCH_NOT_PENDING);
        }

        return [$tenant, $branch];
    }

    /** HARDEN-2: nullable — a missing/deleted locked row is a controlled DEVICE_REVOKED, never a TypeError. */
    private function revalidateLocked(?EdgeDevice $locked, EdgeDevice $expected): void
    {
        if (! $locked
            || $locked->isRevoked()
            || $locked->active_slot !== EdgeDevice::ACTIVE_SLOT
            || (int) $locked->tenant_id !== (int) $expected->tenant_id
            || (int) $locked->branch_id !== (int) $expected->branch_id
            || ! in_array($locked->status, [EdgeDevice::STATUS_PENDING_BOOTSTRAP, EdgeDevice::STATUS_READY], true)) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_REVOKED);
        }
    }

    /* ── create / reuse ──────────────────────────────────────────────────── */

    /** @return array{snapshot: EdgeBootstrapSnapshot, built: bool} */
    public function createOrReuse(EdgeDevice $device): array
    {
        try {
            [$tenant, $branch] = $this->assertContract($device);
            // W-G3 (G3): BEFORE the claim watermark — a backfilled customer identity moves `customers.updated_at`, so doing
            // it here keeps claim == txn == live (never a SOURCE_CHANGED on the very build that repaired the book).
            $this->ensureCustomerIdentities();
            $claimRevision = $this->sourceRevision($branch);

            // EDGE-LOCAL-RUNTIME-1 (Section I): allocate (idempotently) the Cloud-authoritative
            // activation generation for THIS device BEFORE opening the snapshot transaction (the
            // allocator has its own locked+retry txn). The snapshot then carries the epoch so the
            // importer can store it and ack can fence a stale generation.
            $activationEpoch = app(EdgeActivationEpochService::class)->allocateForDevice($device);

            // EDGE-CONFIG-REFRESH-1: allocate (idempotently) the monotonic config revision for THIS
            // watermark before claiming — the snapshot/manifest carries it so the appliance can order
            // refreshes. Same watermark => same revision (a rebuild never mints a new revision).
            $configRevision = app(EdgeConfigRevisionService::class)
                ->allocateForWatermark((int) $tenant->id, (int) $branch->id, $claimRevision);

            $claim = DB::connection('master')->transaction(function () use ($device, $tenant, $branch, $claimRevision, $activationEpoch, $configRevision) {
                $locked = EdgeDevice::whereKey($device->id)->lockForUpdate()->first();
                $this->revalidateLocked($locked, $device);

                $existing = EdgeBootstrapSnapshot::where('edge_device_id', $device->id)
                    ->where('source_revision', $claimRevision)
                    // fix 6: only reuse a snapshot that belongs to the CURRENT activation generation —
                    // a snapshot minted under an older epoch must never be reused/served.
                    ->where('activation_epoch', $activationEpoch)
                    // EDGE-CONFIG-REFRESH-1: and to the CURRENT config revision — if the watermark
                    // reverted to an earlier value (edit then undo), the same content now carries a
                    // NEWER revision, and a snapshot minted under the older revision number must not
                    // be reused (the appliance would refuse it as stale).
                    ->where('config_revision', $configRevision)
                    ->whereIn('status', [
                        EdgeBootstrapSnapshot::STATUS_READY, EdgeBootstrapSnapshot::STATUS_DOWNLOADED,
                        EdgeBootstrapSnapshot::STATUS_ACKNOWLEDGED, EdgeBootstrapSnapshot::STATUS_BUILDING,
                    ])->orderByDesc('id')->first();

                if ($existing && ($existing->isReusable() || $existing->status === EdgeBootstrapSnapshot::STATUS_BUILDING)) {
                    return ['snapshot' => $existing, 'build' => false];
                }

                $snapshot = EdgeBootstrapSnapshot::create([
                    'public_uuid' => (string) Str::uuid(), 'tenant_id' => $tenant->id, 'branch_id' => $branch->id,
                    'edge_device_id' => $device->id, 'schema_version' => self::SCHEMA_VERSION,
                    'status' => EdgeBootstrapSnapshot::STATUS_BUILDING, 'source_revision' => $claimRevision,
                    'activation_epoch' => $activationEpoch, 'config_revision' => $configRevision,
                ]);
                return ['snapshot' => $snapshot, 'build' => true];
            });

            /** @var EdgeBootstrapSnapshot $snapshot */
            $snapshot = $claim['snapshot'];
            $built = false;

            if ($claim['build']) {
                $this->build($snapshot, $tenant, $branch, $device, $claimRevision);
                $built = $snapshot->fresh()->status === EdgeBootstrapSnapshot::STATUS_READY;
            } elseif ($snapshot->status === EdgeBootstrapSnapshot::STATUS_BUILDING) {
                $this->waitForBuild($snapshot);
            }

            return ['snapshot' => $snapshot->fresh(), 'built' => $built];
        } finally {
            $this->tenancy->deactivate();
        }
    }

    private function waitForBuild(EdgeBootstrapSnapshot $snapshot): void
    {
        for ($i = 0; $i < self::BUILD_WAITS; $i++) {
            if (($snapshot->fresh()->status ?? null) !== EdgeBootstrapSnapshot::STATUS_BUILDING) {
                return;
            }
            usleep(self::BUILD_WAIT_MS * 1000);
        }
    }

    private function build(EdgeBootstrapSnapshot $snapshot, Tenant $tenant, Branch $branch, EdgeDevice $device, string $claimRevision): void
    {
        try {
            // Consistent read boundary (MySQL REPEATABLE READ): sections + the txn revision are
            // one coherent point in time.
            [$sections, $txnRevision] = DB::connection('tenant')->transaction(function () use ($tenant, $branch) {
                $s = $this->buildSections($tenant, $branch);
                return [$s, $this->sourceRevision($branch)];
            });

            // HARDEN-2: read a FRESH LIVE revision AFTER the txn closes (own connection, no RR
            // view). Publish only if claim == txn == live — otherwise the source moved during
            // the build and we must not publish a stale snapshot.
            DB::purge('tenant');
            DB::reconnect('tenant');
            $liveRevision = $this->sourceRevision($branch);

            if (! hash_equals($claimRevision, $txnRevision) || ! hash_equals($txnRevision, $liveRevision)) {
                $snapshot->update([
                    'status' => EdgeBootstrapSnapshot::STATUS_FAILED,
                    'failure_code' => EdgeBootstrapException::SOURCE_CHANGED,
                    'last_error' => 'source revision changed during build',
                ]);
                EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->delete();
                throw EdgeBootstrapException::of(EdgeBootstrapException::SOURCE_CHANGED);
            }

            // HARDEN-2: final contract re-check immediately before publishing ready.
            $this->checkContract($device->fresh(), $tenant);

            $summary = [];
            foreach ($sections as $name => $rows) {
                $json = $this->canonicalJson($rows);
                $hash = hash('sha256', $json);
                EdgeBootstrapSnapshotSection::create([
                    'snapshot_id' => $snapshot->id, 'name' => $name, 'content_hash' => $hash,
                    'row_count' => is_array($rows) ? count($rows) : 0, 'payload_gz' => base64_encode(gzencode($json, 6)),
                ]);
                $summary[$name] = ['hash' => $hash, 'count' => is_array($rows) ? count($rows) : 0];
            }

            $snapshot->update([
                'status' => EdgeBootstrapSnapshot::STATUS_READY, 'manifest_hash' => $this->manifestHash($snapshot, $summary),
                'section_summary' => $summary, 'generated_at' => now(), 'expires_at' => now()->addHours(self::TTL_HOURS),
                'failure_code' => null, 'last_error' => null,
            ]);
        } catch (EdgeBootstrapException $e) {
            throw $e;
        } catch (\Throwable $e) {
            $snapshot->update([
                'status' => EdgeBootstrapSnapshot::STATUS_FAILED, 'failure_code' => EdgeBootstrapException::BUILD_FAILED,
                'last_error' => substr($e->getMessage(), 0, 500),
            ]);
            EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->delete();
            Log::error('[edge-bootstrap-audit] build_failed', ['snapshot' => $snapshot->public_uuid, 'error' => substr($e->getMessage(), 0, 190)]);
            throw EdgeBootstrapException::of(EdgeBootstrapException::BUILD_FAILED);
        }
    }

    /* ── manifest / section / acknowledge ────────────────────────────────── */

    public function manifest(EdgeBootstrapSnapshot $snapshot): array
    {
        $this->assertServable($snapshot);
        $tenant = Tenant::find($snapshot->tenant_id);
        return [
            'schema_version' => $snapshot->schema_version, 'snapshot_uuid' => $snapshot->public_uuid,
            'tenant_code' => $tenant?->tenant_code, 'tenant_id' => (int) $snapshot->tenant_id,
            'branch_id' => $snapshot->branch_id, 'status' => $snapshot->status,
            'device_public_uuid' => EdgeDevice::whereKey($snapshot->edge_device_id)->value('public_uuid'),
            'activation_epoch' => $snapshot->activation_epoch !== null ? (int) $snapshot->activation_epoch : null,
            'config_revision' => $snapshot->config_revision !== null ? (int) $snapshot->config_revision : null,
            'config_schema_version' => self::CONFIG_SCHEMA_VERSION,
            'source_revision' => $snapshot->source_revision,
            'manifest_hash' => $snapshot->manifest_hash, 'generated_at' => optional($snapshot->generated_at)->toIso8601String(),
            'expires_at' => optional($snapshot->expires_at)->toIso8601String(), 'sections' => $snapshot->section_summary ?? [],
        ];
    }

    /**
     * Serialise a READY snapshot into the self-contained package the local importer consumes:
     * {manifest, sections:{name:[rows]}}. This is the exact data the authenticated Cloud download API
     * serves (manifest + section payloads) — no miniature alternate format.
     *
     * @return array{manifest: array<string,mixed>, sections: array<string, array<int,array<string,mixed>>>}
     */
    public function exportPackage(EdgeBootstrapSnapshot $snapshot): array
    {
        $manifest = $this->manifest($snapshot);
        $sections = [];
        foreach (EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->orderBy('name')->get() as $section) {
            $sections[$section->name] = json_decode($section->json(), true) ?: [];
        }

        return ['manifest' => $manifest, 'sections' => $sections];
    }

    public function sectionPayload(EdgeBootstrapSnapshot $snapshot, string $name): array
    {
        $this->assertServable($snapshot);
        $section = EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->where('name', $name)->first();
        if (! $section) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_NOT_FOUND);
        }

        // HARDEN-2: VERIFY the stored bytes before recording delivery. A corrupted at-rest
        // payload fails here and is NEVER marked delivered — so acknowledgment stays impossible
        // even if a dishonest client echoes the manifest hash.
        $json = $section->json();
        $liveHash = hash('sha256', $json);
        if (! hash_equals((string) $section->content_hash, $liveHash)) {
            Log::error('[edge-bootstrap-audit] section_corrupted', ['snapshot' => $snapshot->public_uuid, 'section' => $name]);
            throw EdgeBootstrapException::of(EdgeBootstrapException::SECTION_CORRUPTED);
        }

        // Atomic receipt: never lose an increment; delivered_hash is the VERIFIED byte hash.
        DB::connection('master')->table('edge_bootstrap_snapshot_sections')->where('id', $section->id)->update([
            'downloaded_at' => DB::raw('COALESCE(downloaded_at, ' . (DB::connection('master')->getDriverName() === 'sqlite' ? "datetime('now')" : 'NOW()') . ')'),
            'delivered_hash' => $liveHash,
            'attempts' => DB::raw('attempts + 1'),
            'updated_at' => now(),
        ]);

        if ($snapshot->status === EdgeBootstrapSnapshot::STATUS_READY && $this->allSectionsDelivered($snapshot)) {
            $snapshot->forceFill(['downloaded_at' => now(), 'status' => EdgeBootstrapSnapshot::STATUS_DOWNLOADED])->save();
        }

        return ['json' => $json, 'hash' => $liveHash, 'count' => $section->row_count];
    }

    private function allSectionsDelivered(EdgeBootstrapSnapshot $snapshot): bool
    {
        $total = EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->count();
        $done  = EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->whereNotNull('downloaded_at')->count();
        return $total > 0 && $total === $done;
    }

    public function acknowledge(EdgeDevice $device, EdgeBootstrapSnapshot $snapshot, string $schemaVersion, string $manifestHash, array $sectionHashes): array
    {
        try {
            if ((int) $snapshot->edge_device_id !== (int) $device->id) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_NOT_FOUND);
            }

            [$tenant, ] = $this->assertContract($device);   // full contract (subscription/limit/flag/branch)

            if ($schemaVersion !== $snapshot->schema_version || $schemaVersion !== self::SCHEMA_VERSION) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SCHEMA_UNSUPPORTED);
            }
            if ($snapshot->status === EdgeBootstrapSnapshot::STATUS_FAILED || $snapshot->status === EdgeBootstrapSnapshot::STATUS_BUILDING) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_NOT_FOUND);
            }
            if ($snapshot->isExpired()) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_EXPIRED);
            }
            if (! $snapshot->manifest_hash || ! hash_equals((string) $snapshot->manifest_hash, $manifestHash)) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::HASH_MISMATCH);
            }

            $this->assertCompleteDelivery($snapshot, $sectionHashes);

            DB::connection('master')->transaction(function () use ($device, $snapshot, $tenant) {
                $locked = EdgeDevice::whereKey($device->id)->lockForUpdate()->first();
                $this->revalidateLocked($locked, $device);
                $lockedSnap = EdgeBootstrapSnapshot::whereKey($snapshot->id)->lockForUpdate()->first();
                if (! $lockedSnap || $lockedSnap->isExpired()) {
                    throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_EXPIRED);
                }

                // HARDEN-2: FINAL contract re-check under the lock, immediately before writing
                // ready — catches entitlement/subscription/flag/branch/limit changes that landed
                // after the initial check.
                $this->checkContract($locked, $tenant);

                // EDGE-LOCAL-RUNTIME-1 (Section I): fence a stale activation generation. If a newer
                // generation was allocated for this branch (an appliance replacement) after this
                // snapshot was built, its epoch is no longer current and must not be acknowledged.
                if ($lockedSnap->activation_epoch !== null) {
                    $current = app(EdgeActivationEpochService::class)->currentGeneration((int) $lockedSnap->tenant_id, (int) $lockedSnap->branch_id);
                    if ((int) $lockedSnap->activation_epoch !== $current) {
                        throw EdgeBootstrapException::of(EdgeBootstrapException::STALE_ACTIVATION);
                    }
                }

                if (! $lockedSnap->acknowledged_at) {
                    $lockedSnap->forceFill(['status' => EdgeBootstrapSnapshot::STATUS_ACKNOWLEDGED, 'acknowledged_at' => now()])->save();
                }
                if ($locked->status === EdgeDevice::STATUS_PENDING_BOOTSTRAP) {
                    $locked->forceFill(['status' => EdgeDevice::STATUS_READY])->save();
                }
            });

            $this->audit('acknowledged', $snapshot);
            return ['snapshot_uuid' => $snapshot->public_uuid, 'device_status' => EdgeDevice::whereKey($device->id)->value('status'), 'acknowledged' => true];
        } finally {
            $this->tenancy->deactivate();
        }
    }

    private function assertCompleteDelivery(EdgeBootstrapSnapshot $snapshot, array $sectionHashes): void
    {
        $manifest = $snapshot->section_summary ?? [];
        $manifestNames = array_keys($manifest);
        $suppliedNames = array_keys($sectionHashes);
        sort($manifestNames); sort($suppliedNames);
        if ($manifestNames !== $suppliedNames) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::INCOMPLETE);
        }
        foreach ($manifest as $name => $meta) {
            if (! hash_equals((string) $meta['hash'], strtolower((string) $sectionHashes[$name]))) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SECTION_HASH_MISMATCH);
            }
        }
        // Every section must have been VERIFIED-delivered (downloaded_at set AND delivered_hash
        // equals the manifest hash — a corrupted section could not have satisfied this).
        $sections = EdgeBootstrapSnapshotSection::where('snapshot_id', $snapshot->id)->get(['name', 'downloaded_at', 'delivered_hash', 'content_hash']);
        $deliveredOk = $sections->filter(fn ($s) => $s->downloaded_at !== null
            && hash_equals((string) $s->delivered_hash, (string) $s->content_hash))->pluck('name')->all();
        sort($deliveredOk);
        if ($deliveredOk !== $manifestNames) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::INCOMPLETE);
        }
    }

    private function assertServable(EdgeBootstrapSnapshot $snapshot): void
    {
        if ($snapshot->schema_version !== self::SCHEMA_VERSION) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::SCHEMA_UNSUPPORTED);
        }
        if ($snapshot->status === EdgeBootstrapSnapshot::STATUS_FAILED) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::BUILD_FAILED);
        }
        if ($snapshot->status === EdgeBootstrapSnapshot::STATUS_BUILDING) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::BUILD_IN_PROGRESS);
        }
        if ($snapshot->isExpired()) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::SNAPSHOT_EXPIRED);
        }
    }

    /* ── source watermark ────────────────────────────────────────────────── */

    // Protected (not private) for the same reason as buildSections: the watermark behaviour is
    // pinned by executable tests (EdgeConfigWatermarkMySqlTest) through a test-only subclass.
    /**
     * Q — WARM STANDBY FRESHNESS: the branch's CURRENT config watermark and its monotonic revision, advertised to the
     * appliance on every accepted heartbeat. Allocation is idempotent (same watermark → same revision), so the
     * heartbeat path mints a new revision exactly when the config content changed. Tenant must be active.
     *
     * @return array{watermark:string, revision:int}
     */
    public function currentConfigRevision(Tenant $tenant, Branch $branch): array
    {
        $watermark = $this->sourceRevision($branch);
        $revision = app(EdgeConfigRevisionService::class)->allocateForWatermark((int) $tenant->id, (int) $branch->id, $watermark);

        return ['watermark' => $watermark, 'revision' => $revision];
    }

    /**
     * Q — WARM STANDBY FRESHNESS: the config REFRESH package for a paired device at the branch's current watermark —
     * the same real sections a bootstrap ships (EDGE-CONFIG-REFRESH-1 upsert/tombstone contract), stamped with the
     * monotonic config revision the appliance orders refreshes by. Deterministic identity per revision: the same
     * revision always yields the same manifest (one revision = one content), so a re-pull can never conflict.
     * One deliberate exception (24 Nov 2026): restaurant_tables.status still ships as it is now, but occupancy no longer moves
     * the watermark. The appliance ignores it except for 'inactive' (EdgeLocalConfigRefreshApplier::mergeOccupancyStatus). So
     * two ticks applying the SAME revision concurrently (handback orchestrator + worker) may see different content. The loser
     * then gets REVISION_CONFLICT for that tick. It is refused under the meta lock before writing anything, and the next tick
     * sees applied = advertised.
     *
     * Fails closed: contract (entitlement/pairing) as for bootstrap; the device must be the branch's CURRENT
     * activation (a superseded device never receives config). Sections are read at one consistent point in time
     * and published only if the watermark did not move during the read.
     *
     * @return array{manifest:array, sections:array}
     */
    public function refreshPackage(EdgeDevice $device): array
    {
        try {
            [$tenant, $branch] = $this->refreshContract($device);
            $epochs = app(EdgeActivationEpochService::class);
            $activation = $epochs->currentActivation((int) $tenant->id, (int) $branch->id);
            if (! $activation || (string) $activation->device_public_uuid !== (string) $device->public_uuid) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
            }
            $epoch = (int) $activation->generation;
            // W-G3 (G3): identity safety net BEFORE the claim watermark (see createOrReuse) — the repaired rows then mint
            // the new revision this very refresh ships, and claim == txn.
            $this->ensureCustomerIdentities();
            $claim = $this->currentConfigRevision($tenant, $branch);
            [$sections, $txnWatermark] = DB::connection('tenant')->transaction(function () use ($tenant, $branch) {
                return [$this->buildSections($tenant, $branch), $this->sourceRevision($branch)];
            });
            if (! hash_equals($claim['watermark'], $txnWatermark)) {
                throw EdgeBootstrapException::of(EdgeBootstrapException::SOURCE_CHANGED);
            }
            $summary = [];
            foreach ($sections as $name => $rows) {
                $summary[$name] = ['hash' => hash('sha256', $this->canonicalJson($rows)), 'count' => is_array($rows) ? count($rows) : 0];
            }
            $revision = (int) $claim['revision'];
            $snapshotUuid = 'refresh-' . $revision . '-' . substr(hash('sha256', implode('|', [(int) $tenant->id, (int) $branch->id, (string) $device->public_uuid, $epoch, $revision])), 0, 24);
            $manifest = [
                'schema_version' => self::SCHEMA_VERSION,
                'snapshot_uuid' => $snapshotUuid,
                'tenant_code' => (string) $tenant->tenant_code,
                'tenant_id' => (int) $tenant->id,
                'branch_id' => (int) $branch->id,
                'device_public_uuid' => (string) $device->public_uuid,
                'activation_epoch' => $epoch,
                'config_revision' => $revision,
                'config_schema_version' => self::CONFIG_SCHEMA_VERSION,
                'source_revision' => $claim['watermark'],
                'sections' => $summary,
                'generated_at' => now()->toIso8601String(),
            ];
            $manifest['manifest_hash'] = $this->computeManifestHash(
                self::SCHEMA_VERSION, $snapshotUuid, (int) $tenant->id, (int) $branch->id, (string) $device->public_uuid,
                $epoch, $revision, self::CONFIG_SCHEMA_VERSION, $summary
            );

            return ['manifest' => $manifest, 'sections' => $sections];
        } finally {
            $this->tenancy->deactivate();
        }
    }

    /**
     * Q — the contract for a config REFRESH: a paired, un-revoked device in the branch's active slot that is READY or
     * ACTIVE (a running appliance is exactly the warm standby that refreshes), the tenant entitled and the feature on,
     * the branch existing. Unlike the bootstrap contract it does NOT gate on the manual Local-Mode branch status: the
     * lease decides authority; a standby must stay fresh whatever that switch says. Activates the tenant.
     *
     * @return array{0: Tenant, 1: Branch}
     */
    protected function refreshContract(EdgeDevice $device): array
    {
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }
        $this->tenancy->activate($tenant);
        if ($device->isRevoked() || $device->active_slot !== EdgeDevice::ACTIVE_SLOT) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_REVOKED);
        }
        if (! in_array($device->status, [EdgeDevice::STATUS_READY, EdgeDevice::STATUS_ACTIVE], true)) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }
        $current = EdgeDevice::active()->where('tenant_id', $device->tenant_id)->where('branch_id', $device->branch_id)->first();
        if (! $current || (int) $current->id !== (int) $device->id) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::DEVICE_REVOKED);
        }
        if (! $this->entitlement->featureIsEnabled() || ! $this->entitlement->tenantHasOfflineEdgeAccess()) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }
        $branch = Branch::find($device->branch_id);
        if (! $branch) {
            throw EdgeBootstrapException::of(EdgeBootstrapException::NOT_ALLOWED);
        }

        return [$tenant, $branch];
    }

    protected function sourceRevision(Branch $branch): string
    {
        $conn = DB::connection('tenant');
        $b = (int) $branch->id;
        $wm = [];
        $add = function (string $table, ?string $branchCol = null) use ($conn, &$wm, $b) {
            $q = $conn->table($table);
            if ($branchCol) { $q->where($branchCol, $b); }
            $wm[] = $table . '=' . (string) $q->max('updated_at') . '|' . $q->count();
        };
        $termIds = $conn->table('terminals')->where('branch_id', $b)->pluck('id')->all();
        $assignedUserIds = $conn->table('branch_user')->where('branch_id', $b)->where('is_active', 1)->pluck('user_id');
        $userIds = $conn->table('users')
            ->where(fn ($query) => $query->where('default_branch_id', $b)->orWhereIn('id', $assignedUserIds))
            ->pluck('id')->all();

        $add('branches', 'id'); $add('terminals', 'branch_id'); $add('categories'); $add('units');
        $add('products'); $add('product_variants'); $add('product_barcodes'); $add('product_branch_prices', 'branch_id');
        $add('modifier_groups'); $add('modifiers'); $add('combo_components');
        // EDGE-DEALS-MENU-COPY-1: the deals buildSections ships — this branch's AND the all-branch ones (an edit to an
        // all-branch deal must mint a revision too).
        $deals = $conn->table('combos')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id'));
        $wm[] = 'combos=' . (string) $deals->max('updated_at') . '|' . $deals->count();
        // W6 bootstrap v7: product<->group links, global groups (above, no branch filter) and the denomination book.
        $add('product_modifier_group'); $add('currencies'); $add('currency_denominations');
        // W6: the contract generation is part of the watermark, so a schema bump always mints a NEW config revision (an
        // already-bootstrapped appliance applies it as a newer revision instead of a same-revision content conflict).
        $wm[] = 'bootstrap_schema=' . self::SCHEMA_VERSION;
        // EDGE-COPY-BRANCH-SETTINGS-1: the column sets the appliance receives are part of the watermark as well — widening a
        // section (a branch rule, a layout switch) changes the shipped rows without touching any updated_at, and must mint a
        // NEW revision, never a same-revision content conflict.
        $wm[] = 'section_columns=' . $this->sectionColumnsFingerprint();
        $add('payment_methods'); $add('restaurant_floors', 'branch_id');
        // EDGE OFFLINE-READINESS FIX (24 Nov 2026): restaurant_tables and printers by their SHIPPED configuration content, not
        // max(updated_at) — dine-in occupancy and print-agent health rewrite those rows all day (configContentWatermark()).
        // Occupancy (available / occupied / bill_requested / cleaning / reserved) is LOCALLY owned on the appliance
        // (EdgeLocalConfigRefreshApplier::mergeOccupancyStatus): only "disabled or not" is configuration.
        $wm[] = 'restaurant_tables=' . $this->configContentWatermark(
            $conn->table('restaurant_tables')->where('branch_id', $b),
            self::RESTAURANT_TABLE_SECTION_COLUMNS,
            fn (array $row) => ['status' => (string) $row['status'] === 'inactive' ? 'inactive' : 'active'] + $row,
        );
        $add('restaurant_waiters', 'branch_id'); $add('delivery_channels'); $add('delivery_riders', 'branch_id');
        // The same printer set buildSections ships: the branch's printers PLUS the global ones (branch_id NULL).
        $wm[] = 'printers=' . $this->configContentWatermark(
            $conn->table('printers')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id')),
            self::PRINTER_SECTION_COLUMNS,
        );
        $add('receipt_layout_settings', 'branch_id'); $add('category_printer_mappings', 'branch_id');
        $add('service_charge_settings', 'branch_id'); $add('void_reasons'); $add('roles'); $add('permissions');
        // ONLINE-POS PARITY: promo codes and the customer book (delivery / attach customer) are synced config.
        $add('promotions', 'branch_id'); $add('promotion_targets'); $add('customers'); $add('customer_addresses');
        // PHASE 4: an alias minted by the Cloud create-or-match must reach the appliance (its local row is merged on refresh).
        $add('customer_uuid_aliases');
        $add('branch_user', 'branch_id');
        // EDGE-LOCAL-RUNTIME-1 (K): recipe config is now part of the snapshot, so a recipe edit must
        // change the revision and trigger a fresh bootstrap.
        $add('recipes'); $add('recipe_ingredients'); $add('unit_conversions');

        $users = $conn->table('users')->whereIn('id', $userIds ?: [0]);
        $wm[] = 'users=' . (string) $users->max('updated_at') . '|' . $users->count();
        // Phase 3 (approver eligibility): a manager PIN set, replaced or disabled for a branch user changes who may approve
        // offline, so it must mint a new config revision (users[].may_approve_pos follows manager_pins, not users).
        $pins = $conn->table('manager_pins')->whereIn('user_id', $userIds ?: [0])->orderBy('user_id')->get(['user_id', 'is_active']);
        $wm[] = 'manager_pins=' . implode(',', $pins->map(fn ($r) => $r->user_id . ':' . (int) $r->is_active)->all());

        $tps = $conn->table('terminal_printer_settings')->whereIn('terminal_id', $termIds ?: [0]);
        $wm[] = 'terminal_printer_settings=' . (string) $tps->max('updated_at') . '|' . $tps->count();

        // HARDEN-2: hash model_id:role_id PAIRS (not role_id alone) so a role swap between two
        // branch users — same role multiset — still changes the revision.
        $pairs = $conn->table('model_has_roles')->where('model_type', \App\Models\Tenant\User::class)
            ->whereIn('model_id', $userIds ?: [0])->orderBy('model_id')->orderBy('role_id')->get(['model_id', 'role_id']);
        $wm[] = 'model_has_roles=' . implode(',', $pairs->map(fn ($r) => $r->model_id . ':' . $r->role_id)->all());
        $roleIds = $pairs->pluck('role_id')->unique()->all();
        $rolePermissions = $conn->table('role_has_permissions')->whereIn('role_id', $roleIds ?: [0])
            ->orderBy('role_id')->orderBy('permission_id')->get(['role_id', 'permission_id']);
        $wm[] = 'role_has_permissions=' . implode(',', $rolePermissions->map(fn ($r) => $r->role_id . ':' . $r->permission_id)->all());
        $directPermissions = $conn->table('model_has_permissions')->where('model_type', \App\Models\Tenant\User::class)
            ->whereIn('model_id', $userIds ?: [0])->orderBy('model_id')->orderBy('permission_id')->get(['model_id', 'permission_id']);
        $wm[] = 'model_has_permissions=' . implode(',', $directPermissions->map(fn ($r) => $r->model_id . ':' . $r->permission_id)->all());

        return hash('sha256', implode("\n", $wm));
    }

    /**
     * EDGE OFFLINE-READINESS FIX (24 Nov 2026, Khatri) — a watermark component over a table's SHIPPED configuration content (the
     * exact columns buildSections() exports, by id; an insert or delete changes it too) instead of max(updated_at)|count.
     *
     * For the two tables whose rows are rewritten all day by live state that is not configuration:
     *  - printers: every print-agent heartbeat folds health onto each printer it reached, through an Eloquent update that also
     *    moves updated_at (PrintAgentApiController::heartbeat); every print job stamps last_seen_at / last_error;
     *  - restaurant_tables: occupancy and reservation on every dine-in order.
     *
     * Hashing updated_at there minted a config revision on almost every heartbeat at a busy restaurant (~140 per hour). Each one
     * forced a config refresh plus a stock-baseline cutover on the warm standby. An outage between the two left the accepted
     * baseline at the old revision: STOCK_AUTHORITY_READY false, with no supervisor override.
     *
     * Real edits (IP, port, name, role, enabled; a table added, renamed, disabled or removed) still change this hash. It is
     * cheap: a branch has a handful of printers and tables.
     */
    /** The column sets the appliance receives, as one fingerprint — part of the watermark (EDGE-COPY-BRANCH-SETTINGS-1). */
    protected function sectionColumnsFingerprint(): string
    {
        return hash('sha256', json_encode([self::BRANCH_SECTION_COLUMNS, self::RECEIPT_LAYOUT_SECTION_COLUMNS, self::PRINTER_SECTION_COLUMNS, self::RESTAURANT_TABLE_SECTION_COLUMNS]));
    }

    /**
     * The bound branch row, exactly BRANCH_SECTION_COLUMNS, read fresh from the table (never from however the caller loaded the
     * model: a column missing from a partial model would ship as NULL into a NOT NULL local column and fail the refresh).
     */
    private function branchRow(Branch $branch): array
    {
        $row = (array) DB::connection('tenant')->table('branches')->where('id', $branch->id)->first(self::BRANCH_SECTION_COLUMNS);
        foreach (self::BRANCH_BOOLEAN_COLUMNS as $column) {
            $row[$column] = (bool) ($row[$column] ?? false);
        }
        $row['id'] = (int) $row['id'];

        return $row;
    }

    private function configContentWatermark($query, array $columns, ?callable $normalize = null): string
    {
        $rows = [];
        foreach ($query->orderBy('id')->get($columns) as $r) {
            $row = (array) $r;
            $rows[] = $normalize !== null ? $normalize($row) : $row;
        }

        return hash('sha256', $this->canonicalJson($rows)) . '|' . count($rows);
    }

    /**
     * EDGE OFFLINE-READINESS FIX (24 Nov 2026) — the product / variant identities this branch's appliance HOLDS: exactly the ids
     * of the `products` and `product_variants` sections buildSections() ships.
     *  - products: the sellable POS set, plus the raw materials of its active recipes, plus modifier-linked products;
     *  - variants: the active variants of the sellable set, plus the ingredient variants.
     *
     * The stock-baseline issuance names only these. The appliance refuses a WHOLE package that names a product it cannot resolve
     * (EdgeBaselineClient::assertResolvable). Before this, a stocked purchase-only item kept a branch from ever getting a
     * baseline. The queries are the same as buildSections, pinned id for id by EdgeConfigWatermarkMySqlTest.
     *
     * @return array{products: array<int,true>, variants: array<int,true>}
     */
    public function deliveredProductIdentities(Branch $branch): array
    {
        $conn = DB::connection('tenant');
        $b = (int) $branch->id;
        $groupIds = $conn->table('modifier_groups')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id'))->pluck('id')->all();
        $productIds = $conn->table('products')->where('is_sellable', 1)->where('is_pos_visible', 1)->where('status', 'active')->pluck('id')->all();
        $pid = $productIds ?: [0];
        $variantIds = $conn->table('product_variants')->where('is_active', 1)->whereIn('product_id', $pid)->pluck('id')->all();
        $recipeIds = $conn->table('recipes')->where('is_active', 1)->whereIn('product_id', $pid)->pluck('id')->all();
        $ingredients = $conn->table('recipe_ingredients')->whereIn('recipe_id', $recipeIds ?: [0])->get(['product_id', 'product_variant_id']);
        $modifierProductIds = $conn->table('modifiers')->whereIn('modifier_group_id', $groupIds ?: [0])
            ->whereNotNull('linked_product_id')->whereIn('linked_product_id', $conn->table('products')->select('id'))
            ->pluck('linked_product_id')->all();

        $deals = $this->dealShipment($conn, $b);

        $candidates = array_values(array_unique(array_map('intval', array_merge(
            $productIds,
            $ingredients->pluck('product_id')->filter()->all(),
            $modifierProductIds,
            $deals['component_product_ids'],
        ))));
        $products = $conn->table('products')->whereIn('id', $candidates ?: [0])->pluck('id')->all(); // the rows the section ships
        $extraVariantIds = array_values(array_unique(array_merge(
            $ingredients->pluck('product_variant_id')->filter()->map(fn ($x) => (int) $x)->all(),
            $deals['component_variant_ids'],
        )));
        $variants = array_merge(
            $variantIds,
            $extraVariantIds ? $conn->table('product_variants')->whereIn('id', $extraVariantIds)->pluck('id')->all() : [],
        );

        return [
            'products' => array_fill_keys(array_map('intval', $products), true),
            'variants' => array_fill_keys(array_map('intval', $variants), true),
            // EDGE-DEALS-MENU-COPY-1: the deals the appliance holds (the shipped `combos` section).
            'combos' => array_fill_keys($deals['combo_ids'], true),
        ];
    }

    /**
     * EDGE-DEALS-MENU-COPY-1 (11 Dec 2026, a live branch whose Branch Server held NO deal at all) — the deals this branch's
     * appliance holds, and what they need, for buildSections() AND deliveredProductIdentities() (one rule, so the two cannot
     * drift apart; EdgeConfigWatermarkMySqlTest pins them id for id).
     *
     *  - combo_ids: every deal the Online POS can offer this branch — its own (branch_id = branch) AND the all-branch ones
     *    (branch_id NULL; POSController / EdgeLocalPosController / EdgeLocalPosService::expandCombo read exactly that set), any
     *    status: a retired deal still names the bills the returns copy mirrors, and the cashier views filter status themselves.
     *    Before this only branch-bound deals shipped, and only when every component was a POS tile — a branch whose deals are
     *    all "all branches", or whose deals carry a hidden side (rice, chutney), held none.
     *  - component_product_ids: every component product of those deals. The ones outside the sellable set ship as bare rows,
     *    like recipe raw materials: is_pos_visible / status travel as they are, so no tile appears; the cashier views load
     *    them through their deal-component escape (COMBO-COMPONENT-VISIBILITY), as the Online POS does.
     *  - component_variant_ids: each component's own variant plus the active variants of every component product (a deal
     *    line records the variant the component sold as).
     *
     * A deal ships only when every component resolves: its product row exists and its variant (if any) exists. The
     * foreign keys make anything else impossible in normal use, but a row left behind with key checks off would otherwise
     * fail the whole menu copy on the appliance (FK ON) — such a deal is left out instead, and its bills with it (the
     * returns copy holds only bills whose deals ship). A variant filed under another product brings that product along.
     *
     * @return array{combo_ids:int[], component_product_ids:int[], component_variant_ids:int[]}
     */
    private function dealShipment($conn, int $branchId): array
    {
        $candidateIds = $conn->table('combos')->where(fn ($q) => $q->where('branch_id', $branchId)->orWhereNull('branch_id'))
            ->orderBy('id')->pluck('id')->map(fn ($v) => (int) $v)->all();
        $all = $conn->table('combo_components as cc')
            ->leftJoin('products as p', 'p.id', '=', 'cc.product_id')
            ->leftJoin('product_variants as v', 'v.id', '=', 'cc.product_variant_id')
            ->whereIn('cc.combo_id', $candidateIds ?: [0])
            ->get(['cc.combo_id', 'cc.product_id', 'cc.product_variant_id', 'p.id as product_found', 'v.id as variant_found', 'v.product_id as variant_product_id']);
        $broken = $all->filter(fn ($c) => $c->product_found === null || ($c->product_variant_id !== null && $c->variant_found === null))
            ->pluck('combo_id')->map(fn ($v) => (int) $v)->unique()->all();
        $comboIds = array_values(array_diff($candidateIds, $broken));
        $components = $all->filter(fn ($c) => in_array((int) $c->combo_id, $comboIds, true));
        $productIds = $components->pluck('product_id')->concat($components->pluck('variant_product_id'))
            ->filter()->map(fn ($v) => (int) $v)->unique()->sort()->values()->all();
        $variantIds = $components->pluck('product_variant_id')->filter()->map(fn ($v) => (int) $v)
            ->concat($conn->table('product_variants')->where('is_active', 1)->whereIn('product_id', $productIds ?: [0])->pluck('id')->map(fn ($v) => (int) $v))
            ->unique()->sort()->values()->all();

        return ['combo_ids' => $comboIds, 'component_product_ids' => $productIds, 'component_variant_ids' => $variantIds];
    }

    /* ── deterministic branch-scoped sections (allowlists + coherence) ────── */

    /**
     * W-G3 (G3) — Cloud-side safety net: an appliance must NEVER receive a customer without a canonical identity (the Edge
     * sale envelope refuses `customer_uuid` NULL — EdgeSaleEnvelopeBuilder::customerIdentity — so a cashier could not sell
     * to that customer at all). The model (HasCanonicalIdentity) mints it on create and migration 2026_08_08_000010 backfilled,
     * but rows inserted raw (legacy imports, seeds) can still be NULL. Generate-once, idempotent, the migration's own rule:
     * a fresh ULID per NULL row; a populated value is NEVER changed. `updated_at` moves so the config watermark mints the
     * revision that carries the identity to an already-bootstrapped appliance. Memory-bounded (1000 ids per round).
     */
    protected function ensureCustomerIdentities(): int
    {
        $conn = DB::connection('tenant');
        $fixed = 0;
        do {
            $ids = $conn->table('customers')->whereNull('customer_uuid')->orderBy('id')->limit(1000)->pluck('id');
            foreach ($ids as $id) {
                // the NULL predicate re-checked in the UPDATE: a concurrent writer that already minted one wins (0 rows).
                $fixed += $conn->table('customers')->where('id', $id)->whereNull('customer_uuid')
                    ->update(['customer_uuid' => (string) Str::ulid(), 'updated_at' => now()]);
            }
        } while ($ids->count() > 0);

        // PHASE 4 — the same safety net for the two identities the offline add-customer flow matches on: a row written raw
        // (import/seed) without its phone match key gets it from `phone` (THE shared normaliser), and an address without a
        // canonical address_uuid gets one — generate-once, populated values never change, the watermark moves.
        $cursor = 0;
        do {
            // id cursor (not a re-select of NULLs): a phone with no digits has no key and must simply be skipped, never looped on
            $rows = $conn->table('customers')->whereNull('phone_normalized')->whereNotNull('phone')->where('phone', '!=', '')
                ->where('id', '>', $cursor)->orderBy('id')->limit(1000)->get(['id', 'phone']);
            foreach ($rows as $row) {
                $cursor = (int) $row->id;
                $key = \App\Support\PhoneNormalizer::normalize((string) $row->phone);
                if ($key === null) {
                    continue;
                }
                $fixed += $conn->table('customers')->where('id', $row->id)->whereNull('phone_normalized')
                    ->update(['phone_normalized' => $key, 'updated_at' => now()]);
            }
        } while ($rows->count() > 0);
        do {
            $ids = $conn->table('customer_addresses')->whereNull('address_uuid')->orderBy('id')->limit(1000)->pluck('id');
            foreach ($ids as $id) {
                $fixed += $conn->table('customer_addresses')->where('id', $id)->whereNull('address_uuid')
                    ->update(['address_uuid' => (string) Str::ulid(), 'updated_at' => now()]);
            }
        } while ($ids->count() > 0);

        return $fixed;
    }

    protected function buildSections(Tenant $tenant, Branch $branch): array
    {
        $conn = DB::connection('tenant');
        $b = (int) $branch->id;
        $rows = fn ($q, array $cols) => collect($q->orderBy('id')->get($cols))->map(fn ($r) => (array) $r)->all();
        // W-G3 (G3): defence in depth — a no-op after createOrReuse / refreshPackage ran it before their claim.
        $this->ensureCustomerIdentities();

        $terminalIds = $conn->table('terminals')->where('branch_id', $b)->pluck('id')->all();
        // W6 v7: the branch's groups PLUS the global ones (branch_id NULL) — the same set the Online POS offers.
        $groupIds    = $conn->table('modifier_groups')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id'))->pluck('id')->all();

        // Included product set + included ACTIVE variant set (everything else is constrained to these).
        $productIds = $conn->table('products')->where('is_sellable', 1)->where('is_pos_visible', 1)->where('status', 'active')->pluck('id')->all();
        $pid = $productIds ?: [0];
        $variantRowsRaw = $conn->table('product_variants')->where('is_active', 1)->whereIn('product_id', $pid)->orderBy('id')->get(['id', 'product_id', 'sku', 'name', 'barcode', 'selling_price', 'is_default', 'is_active']);
        $variantIds = $variantRowsRaw->pluck('id')->all();
        $vid = $variantIds ?: [0];

        // EDGE-DEALS-MENU-COPY-1 (11 Dec 2026): the deals the Online POS offers this branch — its own AND the all-branch ones
        // (branch_id NULL) — each with every component product (a hidden side such as a rice or a chutney ships as a bare row,
        // never a tile). See dealShipment().
        $deals = $this->dealShipment($conn, $b);
        $cid = $deals['combo_ids'] ?: [0];

        // EDGE-LOCAL-RUNTIME-1 (Section K): recipe configuration for INCLUDED sellable products. This
        // sprint does NOT execute recipe stock — it only makes the config bootstrap CAPABLE of carrying
        // phase-1b recipe config. recipe_ingredients reference raw-material products/variants that are
        // not in the sellable set, so we EXPAND the shipped product/variant/unit coverage to keep the
        // import FK-coherent (parents before children); never a stock baseline.
        $recipeRows = $conn->table('recipes')->where('is_active', 1)->whereIn('product_id', $pid)->orderBy('id')
            ->get(['id', 'product_id', 'name', 'yield_quantity', 'yield_unit_id', 'is_active', 'notes']);
        $recipeIds = $recipeRows->pluck('id')->all();
        $ingredientRows = $conn->table('recipe_ingredients')->whereIn('recipe_id', $recipeIds ?: [0])->orderBy('id')
            ->get(['id', 'recipe_id', 'product_id', 'product_variant_id', 'quantity', 'unit_id', 'cost_override', 'sort_order']);
        $ingredientProductIds = $ingredientRows->pluck('product_id')->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();
        $ingredientVariantIds = $ingredientRows->pluck('product_variant_id')->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();

        // W6 v7: modifiers of the shipped groups ship whole; a modifier's linked product (often a raw ingredient that is not
        // POS-visible) ships as a bare config row so Edge operational stock can consume it. A modifier whose linked product
        // no longer exists is dropped (FK-coherent import).
        $modifierRows = $conn->table('modifiers')->whereIn('modifier_group_id', $groupIds ?: [0])
            ->where(fn ($q) => $q->whereNull('linked_product_id')->orWhereIn('linked_product_id', $conn->table('products')->select('id')))
            ->orderBy('id')
            ->get(['id', 'modifier_group_id', 'name', 'price_delta', 'linked_product_id', 'consume_stock', 'linked_quantity', 'linked_unit_id', 'is_default', 'sort_order', 'status']);
        $modifierProductIds = $modifierRows->pluck('linked_product_id')->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();

        // Full product/variant coverage the appliance must know about = sellable + recipe raw materials + modifier-linked
        // + deal components (EDGE-DEALS-MENU-COPY-1).
        $allProductIds = array_values(array_unique(array_merge($productIds, $ingredientProductIds, $modifierProductIds, $deals['component_product_ids'])));
        $apid = $allProductIds ?: [0];
        $extraVariantIds = array_values(array_unique(array_merge($ingredientVariantIds, $deals['component_variant_ids'])));
        $ingredientVariantRows = $extraVariantIds
            ? $conn->table('product_variants')->whereIn('id', $extraVariantIds)->orderBy('id')
                ->get(['id', 'product_id', 'sku', 'name', 'barcode', 'selling_price', 'is_default', 'is_active'])
            : collect();
        $allVariantRows = collect($variantRowsRaw)->concat($ingredientVariantRows)->unique('id')->values();

        // unit_conversions are tenant-global; ship all, and make sure every unit a recipe/ingredient/
        // conversion references is in the units section (active units may not cover raw-material units).
        $unitConversionRows = $conn->table('unit_conversions')->orderBy('id')->get(['id', 'from_unit_id', 'to_unit_id', 'factor']);
        $referencedUnitIds = collect()
            ->concat($recipeRows->pluck('yield_unit_id'))
            ->concat($ingredientRows->pluck('unit_id'))
            ->concat($unitConversionRows->pluck('from_unit_id'))
            ->concat($unitConversionRows->pluck('to_unit_id'))
            ->concat($modifierRows->pluck('linked_unit_id'))
            ->concat($conn->table('products')->whereIn('id', $apid)->pluck('unit_id'))
            ->filter()->map(fn ($x) => (int) $x)->unique()->values()->all();

        // EDGE-DEALS-MENU-COPY-1 (11 Dec 2026) — FK-COHERENT CATEGORIES. The appliance imports with foreign keys ON, so every
        // category a shipped product / deal / printer mapping (or a shipped category's parent) points at must ship too:
        //  - the menu set stays "active rows of this branch's tree + the shared tree" (CATEGORY-BRANCH-SCOPE-1);
        //  - a referenced INACTIVE category of that tree (and its parent chain) ships as well — inactive, so no pill appears;
        //  - a row pointing at ANOTHER branch's category ships uncategorised: a product additionally hidden from the grid
        //    (is_pos_visible 0 — the Online POS of this branch never shows it either; deal / open-bill escapes still load it),
        //    a deal under the flat "Deals" pill, a category's parent link dropped, a printer mapping for it left out (no item
        //    of this branch can be in that category).
        // Before this, one inactive deal category, or a product filed under the other branch's category, failed the whole
        // menu copy of that branch.
        $mappingRows = $rows($conn->table('category_printer_mappings')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id')),
            ['id', 'branch_id', 'terminal_id', 'category_id', 'printer_id', 'print_role', 'order_type', 'reminder_confirm_on_addition', 'is_active']);
        $productRows = $rows($conn->table('products')->whereIn('id', $apid),
            ['id', 'category_id', 'unit_id', 'sku', 'name', 'slug', 'product_type', 'item_kind', 'is_pos_visible',
             'is_stock_tracked', 'has_variants', 'default_selling_price', 'is_taxable', 'tax_rate_percent', 'image_path', 'status']);
        $comboRows = $rows($conn->table('combos')->whereIn('id', $cid),
            ['id', 'branch_id', 'category_id', 'code', 'name', 'price', 'sort_order', 'status', 'description']);
        $treeCategories = $conn->table('categories')->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $b))
            ->get(['id', 'parent_id', 'is_active'])->keyBy(fn ($r) => (int) $r->id);
        $shipCategory = [];
        $take = function (?int $id) use (&$shipCategory, $treeCategories): void {
            while ($id !== null && $id > 0 && $treeCategories->has($id) && ! isset($shipCategory[$id])) {
                $shipCategory[$id] = true;
                $parent = $treeCategories->get($id)->parent_id;
                $id = $parent !== null ? (int) $parent : null;
            }
        };
        foreach ($treeCategories as $id => $cat) {
            if ((int) $cat->is_active === 1) {
                $take($id);
            }
        }
        foreach ([$productRows, $comboRows, $mappingRows] as $referencing) {
            foreach ($referencing as $r) {
                $take($r['category_id'] !== null ? (int) $r['category_id'] : null);
            }
        }
        $shipped = fn ($id) => $id === null || isset($shipCategory[(int) $id]);
        $categoryRows = array_map(
            fn (array $r) => $shipped($r['parent_id']) ? $r : array_replace($r, ['parent_id' => null]),
            $rows($conn->table('categories')->whereIn('id', array_keys($shipCategory) ?: [0]),
                ['id', 'parent_id', 'branch_id', 'code', 'name', 'slug', 'sort_order', 'is_active']),
        );
        $productRows = array_map(fn (array $r) => $shipped($r['category_id']) ? $r : array_replace($r, ['category_id' => null, 'is_pos_visible' => 0]), $productRows);
        $comboRows = array_map(fn (array $r) => $shipped($r['category_id']) ? $r : array_replace($r, ['category_id' => null]), $comboRows);
        $mappingRows = array_values(array_filter($mappingRows, fn (array $r) => $shipped($r['category_id'])));

        return [
            'tenant' => [['tenant_code' => $tenant->tenant_code, 'business_name' => $tenant->business_name, 'currency_code' => $tenant->currency_code]],
            'branch' => [$this->branchRow($branch)],
            'terminals' => $rows($conn->table('terminals')->where('branch_id', $b)->where('status', 'active'),
                ['id', 'branch_id', 'code', 'name', 'device_identifier', 'requires_shift', 'status']),
            // CATEGORY-BRANCH-SCOPE-1: the appliance receives its own branch's categories plus the
            // shared ones (branch_id NULL) — the same set its cloud POS would show, so the two
            // cannot disagree about the menu. A category bound to ANOTHER branch is withheld, which
            // is also what `assertBranchScoping` now insists on for this section. EDGE-DEALS-MENU-COPY-1: plus every inactive
            // row of that tree a shipped row points at (see $categoryRows above).
            'categories' => $categoryRows,
            'units' => $rows($conn->table('units')->where(fn ($q) => $q->where('is_active', 1)->orWhereIn('id', $referencedUnitIds ?: [0])),
                ['id', 'code', 'name', 'unit_type', 'base_factor', 'is_base', 'is_active']),
            // Products = sellable set PLUS recipe raw-material products (bare config rows), so
            // recipe_ingredients import FK-coherently. Sellable-only sections (variants/barcodes/prices/
            // modifiers) below stay keyed on the sellable set and are unchanged. EDGE-DEALS-MENU-COPY-1: plus every deal
            // component (bare row); a row filed under another branch's category ships uncategorised and hidden ($productRows).
            'products' => $productRows,
            'product_variants' => $allVariantRows->map(fn ($r) => (array) $r)->all(),
            'product_barcodes' => $rows($conn->table('product_barcodes')->whereIn('product_id', $pid)
                ->where(fn ($q) => $q->whereNull('product_variant_id')->orWhereIn('product_variant_id', $vid)),
                ['id', 'product_id', 'product_variant_id', 'barcode', 'barcode_type', 'is_primary']),
            'product_branch_prices' => $rows($conn->table('product_branch_prices')->where('branch_id', $b)->whereIn('product_id', $pid)
                ->where(fn ($q) => $q->whereNull('product_variant_id')->orWhereIn('product_variant_id', $vid)),
                ['id', 'branch_id', 'product_id', 'product_variant_id', 'selling_price', 'minimum_selling_price', 'is_available']),
            'modifier_groups' => $rows($conn->table('modifier_groups')->whereIn('id', $groupIds ?: [0]),
                ['id', 'branch_id', 'name', 'min_select', 'max_select', 'is_required', 'sort_order', 'status']),
            // W6 v7: every modifier of a shipped group (its linked product ships in `products` above).
            'modifiers' => $modifierRows->map(fn ($r) => (array) $r)->all(),
            // W6 v7: which groups apply to which SELLABLE product (Online resolves options through this pivot).
            'product_modifier_group' => $rows($conn->table('product_modifier_group')->whereIn('product_id', $pid)->whereIn('modifier_group_id', $groupIds ?: [0]),
                ['id', 'product_id', 'modifier_group_id', 'sort_order']),
            // PHASE 3 STAGE B (gap A of the same-dataset comparison): `category_id` ships — the shared cashier view derives its pill set
            // from it (POS-COMBO-CATEGORY-1: a combo filed to a category gives that category a pill; only an UNCATEGORISED combo shows the
            // legacy flat "Deals" pill), so without the column an appliance rendered a different pill set than the Online POS on the same
            // data. Categories export every active row of the branch/shared tree above, so the FK is coherent. Same list for the config
            // refresh (refreshPackage → buildSections); bootstrap schema stays v8 (unreleased cycle) — the applier upserts the row as is.
            // EDGE-DEALS-MENU-COPY-1: this branch's deals AND the all-branch ones (branch_id NULL), every status (an inactive deal
            // still names old bills the returns copy mirrors; the cashier views show active ones only).
            'combos' => $comboRows,
            'combo_components' => $rows($conn->table('combo_components')->whereIn('combo_id', $cid),
                ['id', 'combo_id', 'product_id', 'product_variant_id', 'quantity', 'sort_order']),
            // W6 v7: every active method — non-cash rows are DISPLAY-ONLY (Online lists them; Edge shows them disabled). The
            // offline tender rule is unchanged: EdgeLocalPosService::assertPaymentsOffline + the sale envelope accept cash only.
            'payment_methods' => $rows($conn->table('payment_methods')->where('is_active', 1),
                ['id', 'code', 'name', 'method_type', 'requires_reference', 'is_cash_drawer', 'is_active']),
            // W6 v7 (Team 4 C-3): the denomination book for the shift-close count grid (CashCountService reads the default currency).
            'currencies' => $rows($conn->table('currencies'), ['id', 'code', 'name', 'symbol', 'decimal_places', 'is_default', 'is_active']),
            'currency_denominations' => $rows($conn->table('currency_denominations'), ['id', 'currency_id', 'denomination_value', 'denomination_type', 'is_active']),
            'restaurant_floors' => $rows($conn->table('restaurant_floors')->where('branch_id', $b), ['id', 'branch_id', 'name', 'code', 'status', 'sort_order']),
            'restaurant_tables' => $rows($conn->table('restaurant_tables')->where('branch_id', $b), self::RESTAURANT_TABLE_SECTION_COLUMNS),
            'restaurant_waiters' => $rows($conn->table('restaurant_waiters')->where('branch_id', $b), ['id', 'branch_id', 'name', 'code', 'phone', 'status']),
            'delivery_channels' => $rows($conn->table('delivery_channels')->where('is_active', 1)->whereIn('type', self::OFFLINE_DELIVERY_TYPES),
                ['id', 'name', 'type', 'commission_percent', 'is_active', 'sort_order']),
            'delivery_riders' => $rows($conn->table('delivery_riders')->where('branch_id', $b), ['id', 'branch_id', 'name', 'phone', 'status']),
            // EDGE-LOCAL-PRINT-1 (§16) ROUTING PARITY: Cloud PrintRoutingService selects printers with
            // branch_id = branch OR branch_id IS NULL (global defaults). The export must preserve that
            // SAME effective set — a branch-only filter silently dropped global printers, making Edge
            // routing fall back to browser where Cloud would have picked a real device.
            'printers' => $rows($conn->table('printers')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id')),
                self::PRINTER_SECTION_COLUMNS),
            'receipt_layout_settings' => $rows($conn->table('receipt_layout_settings')->where('branch_id', $b),
                self::RECEIPT_LAYOUT_SECTION_COLUMNS),
            // same §16 parity rule: routing accepts branch-or-GLOBAL mappings (EDGE-DEALS-MENU-COPY-1: never one for another
            // branch's category — $mappingRows above).
            'category_printer_mappings' => $mappingRows,
            'terminal_printer_settings' => $rows($conn->table('terminal_printer_settings')->whereIn('terminal_id', $terminalIds ?: [0]), ['id', 'terminal_id', 'receipt_printer_id', 'kot_printer_id', 'auto_print_receipt', 'auto_print_kot']),
            'service_charge_settings' => $rows($conn->table('service_charge_settings')->where('branch_id', $b), ['id', 'branch_id', 'charge_type', 'charge_value', 'order_types', 'is_taxable', 'is_active']),
            'void_reasons' => $rows($conn->table('void_reasons')->where('is_active', 1), ['id', 'name', 'reason_type', 'requires_manager_approval', 'is_active']),
            // ONLINE-POS PARITY: promotions the shared PromotionService resolves offline (branch or tenant-wide),
            // and the customer book so delivery / attach-customer work from the same synced identities.
            'promotions' => $rows($conn->table('promotions')->where('status', 'active')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id')),
                ['id', 'branch_id', 'name', 'code', 'promotion_type', 'discount_type', 'discount_value', 'max_discount_amount', 'min_order_amount', 'order_types', 'requires_code', 'usage_limit', 'used_count', 'starts_at', 'ends_at', 'status', 'priority', 'notes']),
            'promotion_targets' => $rows($conn->table('promotion_targets')->whereIn('promotion_id', $conn->table('promotions')->where('status', 'active')->where(fn ($q) => $q->where('branch_id', $b)->orWhereNull('branch_id'))->select('id')),
                ['id', 'promotion_id', 'target_type', 'target_id']),
            // PHASE 4 (additive within the unreleased v8 generation): phone_normalized (the match key), address_uuid (the
            // address identity) and the alias book, so the applier matches customers / addresses by IDENTITY, not numeric id.
            'customers' => $rows($conn->table('customers')->where('status', 'active'),
                ['id', 'customer_uuid', 'code', 'name', 'phone', 'phone_normalized', 'email', 'address', 'tax_number', 'date_of_birth', 'gender', 'status']),
            'customer_addresses' => $rows($conn->table('customer_addresses')->whereIn('customer_id', $conn->table('customers')->where('status', 'active')->select('id')),
                ['id', 'address_uuid', 'customer_id', 'label', 'address', 'is_default']),
            'customer_uuid_aliases' => collect($conn->table('customer_uuid_aliases')->whereIn('customer_id', $conn->table('customers')->where('status', 'active')->select('id'))
                ->orderBy('alias_uuid')->get(['alias_uuid', 'customer_id', 'customer_uuid', 'source_device_uuid', 'source']))->map(fn ($r) => (array) $r)->all(),
            // EDGE-LOCAL-RUNTIME-1 (Section K) — recipe CONFIG (no stock execution this sprint).
            'recipes' => $recipeRows->map(fn ($r) => (array) $r)->all(),
            'recipe_ingredients' => $ingredientRows->map(fn ($r) => (array) $r)->all(),
            'unit_conversions' => $unitConversionRows->map(fn ($r) => (array) $r)->all(),
            'users' => $this->userSection($conn, $b),
            'roles' => $rows($conn->table('roles')->where('guard_name', 'tenant'), ['id', 'name', 'guard_name']),
            'restrictions' => [[
                'phase' => 'offline-v1', 'blocked_payment_types' => ['card', 'wallet', 'bank_transfer', 'cheque', 'customer_credit'],
                'allowed_payment_types' => self::PHASE1_PAYMENT_TYPES, 'blocked_delivery_types' => ['aggregator'],
                'allowed_delivery_types' => self::OFFLINE_DELIVERY_TYPES,
                'held_kot_cancellation' => $branch->held_kot_cancellation_approval_mode === Branch::KOT_CANCELLATION_AUTO_APPROVE
                    ? 'auto_approve'
                    : 'blocked_requires_online_manager',
                'blocked_capabilities' => ['card_gateway', 'external_aggregator_api', 'customer_credit_ledger', 'returns_against_cloud', 'purchasing', 'stock_operations', 'manufacturing', 'cloud_manager_approval'],
                // EDGE 0.9 (owner, 21 Nov 2026) — the OPTIONAL, default-OFF Automatic Offline Takeover branch setting. ADDED to
                // this INFORMATIONAL row on purpose: the appliance imports every key of the `branch` row as a column (importer
                // insert + refresh-applier update), so a new key there would break every 0.8.x appliance's bootstrap/refresh;
                // restrictions is validated and hashed but never table-imported. Changing the setting touches branches.updated_at,
                // which is part of sourceRevision → a new config revision → the standby pulls it on its next refresh.
                'auto_takeover' => self::autoTakeoverSetting($branch),
            ]],
        ];
    }

    /**
     * EDGE 0.9 — the branch's Automatic Offline Takeover setting as delivered to the appliance:
     * {enabled: bool, after_seconds: int (180–3600, default 300), set_by: ?int user id, set_at: ?ISO-8601}.
     * Effective on the appliance only together with its own kill switch (edge.authority.auto_takeover_allowed, default off).
     *
     * @return array{enabled: bool, after_seconds: int, set_by: ?int, set_at: ?string}
     */
    public static function autoTakeoverSetting(Branch $branch): array
    {
        $after = (int) ($branch->getAttribute('edge_auto_takeover_after_seconds') ?? 300);
        $setAt = $branch->getAttribute('edge_auto_takeover_set_at');

        return [
            'enabled' => (bool) ($branch->getAttribute('edge_auto_takeover_enabled') ?? false),
            'after_seconds' => max(180, min(3600, $after > 0 ? $after : 300)),
            'set_by' => $branch->getAttribute('edge_auto_takeover_set_by_user_id') !== null ? (int) $branch->getAttribute('edge_auto_takeover_set_by_user_id') : null,
            'set_at' => $setAt ? \Illuminate\Support\Carbon::parse((string) $setAt, 'UTC')->toIso8601String() : null,
        ];
    }

    private function userSection($conn, int $branchId): array
    {
        $assignedUserIds = $conn->table('branch_user')->where('branch_id', $branchId)->where('is_active', 1)->pluck('user_id');
        $users = $conn->table('users')
            ->where(fn ($query) => $query->where('default_branch_id', $branchId)->orWhereIn('id', $assignedUserIds))
            ->orderBy('id')
            ->get(['id', 'employee_code', 'name', 'default_branch_id', 'default_terminal_id', 'allowed_order_types', 'default_order_type', 'status', 'locale']);
        $userIds = $users->pluck('id')->all();
        // Phase 3 (approver eligibility, bootstrap v8): the ONE canonical approver flag. A user may approve POS actions on
        // the appliance iff they hold an ACTIVE manager PIN on the Cloud (the Online approval mechanism) AND are active.
        // Only the boolean ships — never the PIN hash (SECRET_FIELDS). Not a permission: never derived from roles.
        $approverIds = $userIds
            ? $conn->table('manager_pins')->whereIn('user_id', $userIds)->where('is_active', 1)->pluck('user_id')->map(fn ($v) => (int) $v)->flip()->all()
            : [];
        $roleMap = [];
        $roleIdsByUser = [];
        $permissionMap = [];
        if ($userIds) {
            foreach ($conn->table('model_has_roles as mhr')->join('roles as r', 'r.id', '=', 'mhr.role_id')
                ->where('mhr.model_type', \App\Models\Tenant\User::class)->whereIn('mhr.model_id', $userIds)
                ->orderBy('r.name')->get(['mhr.model_id as uid', 'mhr.role_id', 'r.name as role']) as $a) {
                $roleMap[$a->uid][] = $a->role;
                $roleIdsByUser[$a->uid][] = (int) $a->role_id;
            }

            $allRoleIds = collect($roleIdsByUser)->flatten()->unique()->all();
            $permissionsByRole = [];
            foreach ($conn->table('role_has_permissions as rhp')->join('permissions as p', 'p.id', '=', 'rhp.permission_id')
                ->whereIn('rhp.role_id', $allRoleIds ?: [0])->orderBy('p.name')
                ->get(['rhp.role_id', 'p.name']) as $permission) {
                $permissionsByRole[$permission->role_id][] = $permission->name;
            }
            foreach ($roleIdsByUser as $userId => $roleIds) {
                foreach ($roleIds as $roleId) {
                    $permissionMap[$userId] = array_merge($permissionMap[$userId] ?? [], $permissionsByRole[$roleId] ?? []);
                }
            }
            foreach ($conn->table('model_has_permissions as mhp')->join('permissions as p', 'p.id', '=', 'mhp.permission_id')
                ->where('mhp.model_type', \App\Models\Tenant\User::class)->whereIn('mhp.model_id', $userIds)
                ->orderBy('p.name')->get(['mhp.model_id as uid', 'p.name']) as $permission) {
                $permissionMap[$permission->uid][] = $permission->name;
            }
        }
        // 0.9.3: never a default branch / counter the Branch Server does not have (FK 1452 refused the whole copy) — EdgeUserBranchReferences.
        $branchTerminalIds = $conn->table('terminals')->where('branch_id', $branchId)->where('status', 'active')->pluck('id')->map(fn ($v) => (int) $v)->all();

        return collect($users)->map(fn ($u) => EdgeUserBranchReferences::normalise([
            'id' => $u->id, 'employee_code' => $u->employee_code, 'name' => $u->name, 'default_branch_id' => $u->default_branch_id,
            'default_terminal_id' => $u->default_terminal_id, 'status' => $u->status, 'locale' => $u->locale,
            'allowed_order_types' => json_decode($u->allowed_order_types ?: '[]', true) ?: array_keys(\App\Models\Tenant\User::ORDER_TYPES),
            'default_order_type' => $u->default_order_type,
            'may_approve_pos' => isset($approverIds[(int) $u->id]) && $u->status === 'active',
            'roles' => $roleMap[$u->id] ?? [],
            'permissions' => collect($permissionMap[$u->id] ?? [])->unique()->sort()->values()->all(),
        ], $branchId, $branchTerminalIds))->all();
    }

    /* ── determinism helpers ─────────────────────────────────────────────── */

    public function canonicalJson(mixed $data): string
    {
        return EdgeCanonicalJson::encode($data); // P5: the dependency-free shared strategy (appliance classes use it directly)
    }

    // canonicalize() moved to EdgeCanonicalJson (P5).

    private function manifestHash(EdgeBootstrapSnapshot $snapshot, array $summary): string
    {
        return $this->computeManifestHash(
            (string) $snapshot->schema_version,
            (string) $snapshot->public_uuid,
            (int) $snapshot->tenant_id,
            (int) $snapshot->branch_id,
            EdgeDevice::whereKey($snapshot->edge_device_id)->value('public_uuid'),
            $snapshot->activation_epoch !== null ? (int) $snapshot->activation_epoch : null,
            $snapshot->config_revision !== null ? (int) $snapshot->config_revision : null,
            self::CONFIG_SCHEMA_VERSION,
            $summary,
        );
    }

    /**
     * The ONE manifest-hash formula, used both when building a snapshot and by the local importer to
     * re-verify a package self-consistently. Any change here is a wire-contract change.
     * EDGE-CONFIG-REFRESH-1 (v5): config_revision + config_schema_version are INSIDE the hash so a
     * revision number can never be tampered with independently of the manifest.
     */
    public function computeManifestHash(
        string $schemaVersion,
        string $snapshotUuid,
        int $tenantId,
        int $branchId,
        ?string $deviceUuid,
        ?int $activationEpoch,
        ?int $configRevision,
        string $configSchemaVersion,
        array $sectionSummary,
    ): string {
        return EdgeCanonicalJson::manifestHash($schemaVersion, $snapshotUuid, $tenantId, $branchId, $deviceUuid, $activationEpoch, $configRevision, $configSchemaVersion, $sectionSummary);
    }

    public function audit(string $event, EdgeBootstrapSnapshot $snapshot): void
    {
        Log::info("[edge-bootstrap-audit] {$event}", ['snapshot' => $snapshot->public_uuid, 'tenant_id' => $snapshot->tenant_id, 'branch_id' => $snapshot->branch_id]);
    }
}
