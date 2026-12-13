<?php

namespace App\Services\Edge;

use App\Models\Edge\EdgeLocalMeta;
use App\Models\Edge\EdgeSyncOutbox;
use App\Support\EdgeApplianceLayout;
use App\Support\EdgeLocalDatabase;
use App\Support\EdgeRuntime;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * P4 §11 — the ONE operator/admin health report for the Branch Server (command `edge:local:health` and the
 * cashier-facing status page read the SAME report).
 *
 * Non-secret by construction: it names services, states, counts, watermarks, versions and paths — never a DB
 * password, device secret, recovery key, app key, token or card data. Every section is guarded so a broken DB or
 * an unbound box still yields a report (with the problem named) instead of a stack trace.
 */
class EdgeApplianceHealthService
{
    public const STATUS_STANDBY_READY = 'STANDBY_READY';
    public const STATUS_LOCAL_ACTIVE = 'LOCAL_ACTIVE';
    public const STATUS_TRANSITION = 'TRANSITION';
    public const STATUS_DEGRADED = 'DEGRADED';
    public const STATUS_NOT_BOUND = 'NOT_BOUND';

    public function __construct(
        private readonly EdgeBranchContext $context,
        private readonly EdgeLocalPrintWorkerSupervisor $printWorker,
        private readonly EdgeLocalAuthorityWorkerSupervisor $authorityWorker,
    ) {
    }

    public function report(): array
    {
        $problems = [];
        $runtime = $this->runtime($problems);
        $db = $this->database($problems);
        $meta = $db['reachable'] ? $this->meta() : null;
        $binding = $this->binding($meta, $problems);
        $authority = $this->authority($meta, $problems);
        $freshness = $this->freshness($meta, $problems);
        $sync = $this->sync($meta, $problems);
        $workers = $this->workers($meta, $problems);
        $print = $this->print($meta, $problems);
        $backup = $this->backup($meta, $problems);
        $update = $this->update($problems);
        $gateway = $this->gateway($problems);
        $integrity = $this->integrity($problems);
        $layout = EdgeApplianceLayout::describe();

        $status = $this->overall($meta, $authority, $problems);

        return [
            'status' => $status,
            'status_label' => $this->label($status),
            'generated_at' => now()->toIso8601String(),
            'problems' => array_values(array_unique($problems)),
            'runtime' => $runtime,
            'database' => $db,
            'binding' => $binding,
            'authority' => $authority,
            'freshness' => $freshness,
            'sync' => $sync,
            'workers' => $workers,
            'print' => $print,
            'backup' => $backup,
            'update' => $update,
            'gateway' => $gateway,
            'integrity' => $integrity,
            'layout' => $layout,
            'print_architecture' => (array) config('edge.print_architecture'),
            // EDGE 0.9: the EFFECTIVE optional Automatic Offline Takeover (Cloud branch setting AND appliance kill switch; default
            // off). The takeover itself is always the engine's; this only reports whether the automatic trigger may call it.
            'auto_failover_enabled' => $this->autoTakeover()['enabled'],
            'auto_takeover' => $this->autoTakeover(),
        ];
    }

    // ── sections ────────────────────────────────────────────────────────────

    private function runtime(array &$problems): array
    {
        $boot = [];
        try {
            $boot = EdgeRuntime::bootProblems();
        } catch (Throwable $e) {
            $boot = [$e->getMessage()];
        }
        foreach ($boot as $p) {
            $problems[] = 'Runtime: ' . $p;
        }
        $manifest = [];
        $path = base_path('edge-build-manifest.json');
        if (is_file($path)) {
            $manifest = json_decode((string) file_get_contents($path), true) ?: [];
        }

        return [
            'mode' => (string) config('app.role', 'cloud'),
            'edge_app_version' => (string) config('edge.app_version'),
            'config_schema' => (string) config('edge.config_schema'),
            'bootstrap_schema' => (string) config('edge.bootstrap_schema'),
            'php_version' => PHP_VERSION,
            'packaged_artifact' => EdgeRuntime::isPackagedEdgeArtifact(),
            'artifact_commit' => $manifest['git_commit'] ?? null,
            'artifact_build_mode' => $manifest['build_mode'] ?? null,
            'artifact_manifest_hash' => isset($manifest['manifest_hash']) ? substr((string) $manifest['manifest_hash'], 0, 16) . '…' : null,
            'boot_problems' => $boot,
            'log_channel' => (string) config('logging.default'),
            'session_driver' => (string) config('session.driver'),
        ];
    }

    private function database(array &$problems): array
    {
        $reachable = false;
        $version = null;
        $error = null;
        try {
            $version = (string) (DB::connection('tenant')->selectOne('select version() as v')->v ?? '');
            $reachable = true;
        } catch (Throwable $e) {
            $error = get_class($e);
            $problems[] = 'Local database unreachable.';
        }
        $schemaOk = null;
        if ($reachable) {
            try {
                $schemaOk = Schema::connection('tenant')->hasTable('edge_local_meta') && Schema::connection('tenant')->hasTable('edge_sync_outbox');
                if (! $schemaOk) {
                    $problems[] = 'Local database schema is not initialised (run edge:local:db-init).';
                }
            } catch (Throwable) {
                $schemaOk = false;
            }
        }

        return [
            'reachable' => $reachable,
            'host' => EdgeLocalDatabase::host(),
            'database' => EdgeLocalDatabase::database(),
            'server_version' => $version,
            'schema_present' => $schemaOk,
            'safe_target' => EdgeLocalDatabase::unsafeReason() === null,
            'error' => $error,
        ];
    }

    private function meta(): ?EdgeLocalMeta
    {
        try {
            return $this->context->tryCurrent();
        } catch (Throwable) {
            return null;
        }
    }

    private function binding(?EdgeLocalMeta $meta, array &$problems): array
    {
        if (! $meta) {
            $problems[] = 'Appliance is not bound to a branch yet (pair + bootstrap-pull).';

            return ['bound' => false];
        }
        $credentials = 0;
        try {
            $credentials = (int) DB::connection('tenant')->table('edge_local_user_credentials')
                ->where('branch_id', (int) $meta->branch_id)->where('activation_epoch', (int) $meta->activation_epoch)->where('status', 'active')->count();
        } catch (Throwable) {
        }
        if ($credentials === 0) {
            $problems[] = 'No enrolled local users (run edge:local:enroll).';
        }
        $deviceConfigured = trim((string) config('edge.sync.device_id', '')) !== '' && trim((string) config('edge.sync.device_secret', '')) !== '';
        if (! $deviceConfigured) {
            $problems[] = 'Device identity missing from the appliance configuration.';
        }

        return [
            'bound' => $meta->runtime_state === EdgeLocalMeta::STATE_BOOTSTRAPPED,
            'runtime_state' => (string) $meta->runtime_state,
            'tenant_code' => $meta->tenant_code,
            'tenant_id' => (int) $meta->tenant_id,
            'branch_id' => (int) $meta->branch_id,
            'device_uuid' => $meta->device_uuid,
            'device_identity_configured' => $deviceConfigured,
            'device_identity_matches' => $deviceConfigured && (string) config('edge.sync.device_id') === (string) $meta->device_uuid,
            'activation_epoch' => (int) $meta->activation_epoch,
            'bootstrap_schema' => $meta->bootstrap_schema,
            'config_schema_version' => $meta->config_schema_version,
            'schema_compatible' => (string) $meta->bootstrap_schema === (string) config('edge.bootstrap_schema') && (string) $meta->config_schema_version === (string) config('edge.config_schema'),
            'imported_at' => optional($meta->imported_at)->toIso8601String(),
            'enrolled_local_users' => $credentials,
        ];
    }

    private function authority(?EdgeLocalMeta $meta, array &$problems): array
    {
        if (! $meta) {
            return ['state' => null, 'connection_state' => null];
        }
        $lastAck = $meta->authority_last_ack_at ? Carbon::parse($meta->authority_last_ack_at) : null;
        $state = (string) ($meta->authority_state ?? 'standby');
        $conn = (string) ($meta->connection_state ?? 'unknown');
        if ($lastAck === null) {
            $problems[] = 'The Cloud has never acknowledged a heartbeat from this appliance.';
        }
        if (in_array($conn, ['unstable', 'lost'], true)) {
            $problems[] = 'Cloud connection is ' . $conn . '.';
        }
        $gates = [];
        try {
            $gates = app(EdgeAuthorityService::class)->gates();
        } catch (Throwable $e) {
            $gates = ['error' => get_class($e)];
        }
        $blockers = [];
        if ($state === 'local_active') {
            try {
                $blockers = array_column(app(EdgeHandbackOrchestrator::class)->assess()['blockers'] ?? [], 'code');
            } catch (Throwable) {
            }
        }

        return [
            'state' => $state,
            'state_reason' => $meta->authority_state_reason,
            'connection_state' => $conn,
            'connection_state_since' => optional($meta->connection_state_since)->toIso8601String(),
            'connection_state_reason' => $meta->connection_state_reason,
            'last_heartbeat_ack_at' => $lastAck?->toIso8601String(),
            'last_heartbeat_ack_age_seconds' => $lastAck ? max(0, (int) $lastAck->diffInSeconds(now())) : null,
            'last_heartbeat_failure_at' => optional($meta->authority_last_failure_at)->toIso8601String(),
            'consecutive_failures' => (int) ($meta->heartbeat_consecutive_failures ?? 0),
            'consecutive_acks' => (int) ($meta->heartbeat_consecutive_acks ?? 0),
            'cloud_holder_seen' => $meta->authority_cloud_holder_seen,
            'takeover_at' => optional($meta->authority_takeover_at)->toIso8601String(),
            'handed_back_at' => $meta->handed_back_at ?? null,
            'gates' => $gates,
            'handback_blockers' => $blockers,
            'require_confirmation' => (bool) config('edge.authority.require_confirmation', true),
            'auto_failover' => $this->autoTakeover()['enabled'],
            'auto_takeover' => $this->autoTakeover(),
        ];
    }

    /** EDGE 0.9 — the optional Automatic Offline Takeover state (effective enabled, after N s, kill switch, last decision). */
    private function autoTakeover(): array
    {
        try {
            return app(\App\Services\Edge\AutoTakeover\AutoTakeoverEvaluator::class)->status();
        } catch (Throwable) {
            return ['cloud_enabled' => false, 'allowed' => false, 'enabled' => false, 'after_seconds' => \App\Services\Edge\AutoTakeover\AutoTakeoverEvaluator::DEFAULT_AFTER,
                'last_decision' => null, 'last_reasons' => null, 'last_decision_at' => null, 'cloud_skew_seconds' => null];
        }
    }

    private function freshness(?EdgeLocalMeta $meta, array &$problems): array
    {
        if (! $meta) {
            return [];
        }
        $out = [];
        try {
            $f = app(EdgeStandbyFreshnessService::class)->freshEnough();
            $out['config'] = ['ok' => (bool) ($f['config_ok'] ?? false), 'applied_revision' => (int) ($meta->last_applied_config_revision ?? 0), 'cloud_revision_seen' => $meta->standby_config_revision_seen !== null ? (int) $meta->standby_config_revision_seen : null, 'refreshed_at' => optional($meta->standby_config_refreshed_at)->toIso8601String()];
            $out['stock'] = ['ok' => (bool) ($f['stock_ok'] ?? false), 'watermark_seen' => $this->short($meta->standby_stock_watermark_seen), 'refreshed_at' => optional($meta->standby_stock_refreshed_at)->toIso8601String(), 'reasons' => (array) ($f['reasons'] ?? [])];
        } catch (Throwable $e) {
            $out['config'] = ['ok' => false, 'error' => get_class($e)];
            $out['stock'] = ['ok' => false, 'error' => get_class($e)];
        }
        foreach ([
            'returnable' => [EdgeReturnableSaleCacheService::class, 'returnable_cache_watermark', 'standby_returnable_watermark_seen', 'returnable_cache_refreshed_at'],
            'supplier_finance' => [EdgeSupplierFinanceCacheService::class, 'supplier_finance_cache_watermark', 'standby_supplier_finance_watermark_seen', 'supplier_finance_cache_refreshed_at'],
            'purchase_return' => [EdgePurchaseReturnCacheService::class, 'purchase_return_cache_watermark', 'standby_purchase_return_watermark_seen', 'purchase_return_cache_refreshed_at'],
        ] as $key => [$class, $wm, $seen, $at]) {
            try {
                $fr = app($class)->freshness();
                $out[$key] = ['ok' => (bool) ($fr['ok'] ?? false), 'watermark' => $this->short($meta->{$wm} ?? null), 'watermark_seen' => $this->short($meta->{$seen} ?? null), 'refreshed_at' => optional($meta->{$at})->toIso8601String(), 'reasons' => (array) ($fr['reasons'] ?? []), 'note' => $fr['note'] ?? null];
            } catch (Throwable $e) {
                $out[$key] = ['ok' => false, 'error' => get_class($e)];
            }
        }
        $stale = array_keys(array_filter($out, fn ($s) => ($s['ok'] ?? false) !== true));
        if ($stale !== [] && (string) ($meta->authority_state ?? 'standby') !== 'local_active') {
            $problems[] = 'Warm-standby cache not current: ' . implode(', ', $stale) . '.';
        }

        return $out;
    }

    private function sync(?EdgeLocalMeta $meta, array &$problems): array
    {
        if (! $meta) {
            return [];
        }
        try {
            $q = fn () => DB::connection('tenant')->table('edge_sync_outbox');
            $pending = (int) $q()->where('state', EdgeSyncOutbox::STATE_PENDING)->count();
            $leased = (int) $q()->where('state', EdgeSyncOutbox::STATE_LEASED)->count();
            $failed = (int) $q()->where('state', EdgeSyncOutbox::STATE_FAILED_PERMANENT)->count();
            $acked = (int) $q()->where('state', EdgeSyncOutbox::STATE_ACKNOWLEDGED)->count();
            $lastAck = $q()->whereNotNull('acknowledged_at')->max('acknowledged_at');
            $oldestPending = $q()->where('state', EdgeSyncOutbox::STATE_PENDING)->min('created_at');
            $byFamily = $q()->whereIn('state', [EdgeSyncOutbox::STATE_PENDING, EdgeSyncOutbox::STATE_LEASED, EdgeSyncOutbox::STATE_FAILED_PERMANENT])
                ->selectRaw('envelope_schema_version as family, state, count(*) as n')->groupBy('envelope_schema_version', 'state')->get()
                ->map(fn ($r) => ['family' => (string) $r->family, 'state' => (string) $r->state, 'count' => (int) $r->n])->all();
            $permanent = $q()->where('state', EdgeSyncOutbox::STATE_FAILED_PERMANENT)->orderByDesc('id')->limit(10)->get(['sale_uuid', 'envelope_schema_version', 'last_error', 'updated_at'])
                ->map(fn ($r) => ['uuid' => (string) $r->sale_uuid, 'family' => (string) $r->envelope_schema_version, 'error' => mb_substr((string) $r->last_error, 0, 160), 'at' => (string) $r->updated_at])->all();
            if ($failed > 0) {
                $problems[] = $failed . ' event(s) permanently refused by the Cloud — supervisor review required.';
            }
            // 0.9.3: events that stepped aside (the Cloud did not accept them yet) — retried by themselves, shown so a person
            // can see why; the others keep going.
            $aside = fn () => $q()->where('state', EdgeSyncOutbox::STATE_LEASED)->where('lease_owner', 'like', 'backoff:%');
            $waiting = (int) $aside()->count();
            $waitingList = $aside()->orderBy('id')->limit(5)->get(['sale_uuid', 'envelope_schema_version', 'attempts', 'last_error', 'lease_expires_at'])
                ->map(fn ($r) => ['uuid' => (string) $r->sale_uuid, 'family' => (string) $r->envelope_schema_version, 'attempts' => (int) $r->attempts,
                    'error' => mb_substr((string) $r->last_error, 0, 160), 'retry_at' => $r->lease_expires_at ? Carbon::parse($r->lease_expires_at)->toIso8601String() : null])->all();
            if ((int) $aside()->where('attempts', '>=', 3)->count() > 0) {
                $problems[] = $waiting . ' event(s) not accepted by the Cloud yet — retried automatically; the others are sent. See Sync to Cloud for the reason.';
            }

            return [
                'outbox_waiting_retry' => $waiting, 'waiting_retry' => $waitingList,
                'outbox_pending' => $pending, 'outbox_leased' => $leased, 'outbox_failed_permanent' => $failed, 'outbox_acknowledged' => $acked,
                'last_acknowledged_at' => $lastAck ? Carbon::parse($lastAck)->toIso8601String() : null,
                'oldest_pending_at' => $oldestPending ? Carbon::parse($oldestPending)->toIso8601String() : null,
                'reconcile_clean_at' => optional($meta->reconcile_clean_at)->toIso8601String(),
                'open_by_family' => $byFamily,
                'permanent_failures' => $permanent,
            ];
        } catch (Throwable $e) {
            return ['error' => get_class($e)];
        }
    }

    private function workers(?EdgeLocalMeta $meta, array &$problems): array
    {
        $print = ['state' => 'unknown'];
        $authority = ['installed' => null, 'running' => false];
        try {
            $print = $this->printWorker->health();
        } catch (Throwable $e) {
            $print = ['state' => 'error', 'error' => get_class($e)];
        }
        try {
            $authority = $this->authorityWorker->health();
        } catch (Throwable $e) {
            $authority = ['installed' => null, 'running' => false, 'error' => get_class($e)];
        }
        if ($meta && ($print['state'] ?? '') !== 'running') {
            // 0.8.3: a STALE worker is told apart by its recorded process — wedged (alive, not beating) vs gone (crashed).
            $verdict = $print['process']['verdict'] ?? null;
            $problems[] = 'Local print worker is ' . (string) ($print['state'] ?? 'unknown')
                . ($verdict === 'stale_process_alive' ? ' (process alive but not heartbeating - wedged; a supervised restart takes the slot over)' : ($verdict === 'stale_process_gone' ? ' (process gone - crashed or not restarted after boot)' : '')) . '.';
        }
        if ($meta && ! ($authority['running'] ?? false)) {
            $verdict = $authority['process']['verdict'] ?? null;
            $problems[] = 'Authority/heartbeat worker is not running'
                . ($verdict === 'stale_process_alive' ? ' (process alive but not heartbeating - wedged)' : ($verdict === 'stale_process_gone' ? ' (process gone - crashed or not restarted after boot)' : '')) . '.';
        }
        $plan = [];
        try {
            $plan = array_map(fn ($t) => ['task' => $t['name'], 'command' => $t['artisan_command'], 'kind' => $t['kind'], 'listen' => $t['listen'] ?? null], app(EdgeSupervisionPlan::class)->tasks(PHP_BINARY, base_path()));
            $plan[] = ['task' => EdgeSupervisionPlan::GATEWAY_TASK, 'command' => 'nginx (TLS gateway)', 'kind' => 'continuous', 'listen' => '0.0.0.0:' . (int) config('edge.gateway.https_port', 443)];
        } catch (Throwable) {
        }

        return [
            'print_worker' => $print,
            'authority_worker' => $authority,
            // F-FB4-1 (0.8.1): a listening port is NOT a live cashier backend — the P4 pipe deadlock left both backends listening
            // and dead. Each backend is probed over HTTP on its OWN loopback port (bounded timeouts) and its supervisor status file is
            // read; a backend that listens but does not answer, or whose supervisor reports failing, is a cashier-service problem.
            'web_backends' => $this->webBackends($meta, $problems),
            'planned_tasks' => $plan,
        ];
    }

    private function print(?EdgeLocalMeta $meta, array &$problems): array
    {
        if (! $meta) {
            return [];
        }
        try {
            $branchId = (int) $meta->branch_id;
            $printers = DB::connection('tenant')->table('printers')->where('is_active', 1)
                ->where(fn ($q) => $q->whereNull('branch_id')->orWhere('branch_id', $branchId))
                ->get(['id', 'name', 'printer_type', 'print_role', 'ip_address', 'port'])
                ->map(fn ($p) => ['id' => (int) $p->id, 'name' => (string) $p->name, 'type' => (string) $p->printer_type, 'role' => (string) $p->print_role, 'ip' => $p->ip_address, 'port' => $p->port !== null ? (int) $p->port : null,
                    'edge_capable' => $p->printer_type === 'network' && ! empty($p->ip_address)])->all();
            $jobs = [];
            if (Schema::connection('tenant')->hasTable('print_jobs')) {
                $jobs = DB::connection('tenant')->table('print_jobs')->where('branch_id', $branchId)->selectRaw('print_status, count(*) as n')->groupBy('print_status')->pluck('n', 'print_status')->map(fn ($n) => (int) $n)->all();
            }
            $usb = array_filter($printers, fn ($p) => $p['type'] === 'usb');
            if ($usb !== []) {
                $problems[] = count($usb) . ' USB printer(s) configured — USB printing is Online-only until the dual-mode agent exists.';
            }

            // 0.8.3 (G1): FAILED print jobs are a cashier-visible defect, not a count. Per printer, so the line names what to fix.
            $failed = [];
            if (Schema::connection('tenant')->hasTable('print_jobs')) {
                $failed = DB::connection('tenant')->table('print_jobs')->where('branch_id', $branchId)->where('print_status', 'failed')
                    ->selectRaw('printer_id, count(*) as n, max(failed_at) as last_failed_at, max(error_message) as sample_error')
                    ->groupBy('printer_id')->get()->map(fn ($r) => ['printer_id' => $r->printer_id !== null ? (int) $r->printer_id : null, 'count' => (int) $r->n, 'last_failed_at' => $r->last_failed_at, 'sample_error' => $r->sample_error !== null ? mb_substr((string) $r->sample_error, 0, 160) : null])->all();
            }
            $names = array_column($printers, 'name', 'id');
            foreach ($failed as $f) {
                $label = $f['printer_id'] !== null ? ($names[$f['printer_id']] ?? ('printer #' . $f['printer_id'])) : 'no printer';
                $problems[] = $f['count'] . ' print job(s) FAILED on ' . $label . ' — retry or dismiss from Recent Prints' . ($f['sample_error'] ? ' (last error: ' . $f['sample_error'] . ')' : '') . '.';
            }
            $terminalDeliveries = Schema::connection('tenant')->hasTable('edge_local_print_deliveries')
                ? (int) DB::connection('tenant')->table('edge_local_print_deliveries')->where('delivery_state', 'terminal_failed')->count() : 0;

            // 0.8.3 (G2): reachability — one bounded TCP connect per Edge-capable printer (never a byte written).
            $probeOn = (bool) config('edge.print.reachability_probe', true);
            $timeout = (float) config('edge.print.reachability_timeout_seconds', EdgePrinterReachabilityProbe::DEFAULT_TIMEOUT_SECONDS);
            $probed = 0;
            foreach ($printers as &$p) {
                $p['reachability'] = null;
                if (! $probeOn || ! $p['edge_capable'] || $probed >= EdgePrinterReachabilityProbe::MAX_PRINTERS_PER_REPORT) {
                    continue;
                }
                $probed++;
                $r = app(EdgePrinterReachabilityProbe::class)->probe((string) $p['ip'], (int) ($p['port'] ?: 9100), $timeout);
                $p['reachability'] = $r;
                if ($r['status'] !== EdgePrinterReachabilityProbe::REACHABLE) {
                    $problems[] = 'Printer ' . $p['name'] . ' (' . $p['ip'] . ':' . (int) ($p['port'] ?: 9100) . ') is not reachable: ' . $r['status'] . ' — ' . $r['detail'] . '.';
                }
            }
            unset($p);

            return ['printers' => $printers, 'jobs_by_status' => $jobs, 'failed_jobs_by_printer' => $failed, 'terminal_failed_deliveries' => $terminalDeliveries,
                'reachability_probe' => ['enabled' => $probeOn, 'timeout_seconds' => $timeout, 'probed' => $probed],
                'network_printers_edge_direct' => count(array_filter($printers, fn ($p) => $p['edge_capable']))];
        } catch (Throwable $e) {
            return ['error' => get_class($e)];
        }
    }

    private function backup(?EdgeLocalMeta $meta, array &$problems): array
    {
        $configured = trim((string) config('edge.backup.recovery_key', '')) !== '';
        if (! $configured) {
            $problems[] = 'Backup recovery key not configured — backups cannot be sealed.';
        }
        $last = null;
        try {
            if ($meta && Schema::connection('tenant')->hasTable('edge_local_backups')) {
                $row = DB::connection('tenant')->table('edge_local_backups')->orderByDesc('id')->first();
                if ($row) {
                    $last = ['backup_uuid' => (string) $row->backup_uuid, 'created_at' => (string) $row->created_at, 'age_seconds' => max(0, (int) Carbon::parse($row->created_at)->diffInSeconds(now())), 'size_bytes' => (int) $row->size_bytes, 'status' => (string) $row->status, 'file_present' => is_file((string) $row->path)];
                    if ($last['age_seconds'] > 2 * 3600) {
                        $problems[] = 'Last backup is older than 2 hours.';
                    }
                    if ($last['status'] === EdgeBackupService::STATUS_PARTIAL) {
                        $problems[] = 'Last backup was PARTIAL — a local table could not be read (a self-heal was requested).';
                    }
                } elseif ($meta->runtime_state === EdgeLocalMeta::STATE_BOOTSTRAPPED) {
                    $problems[] = 'No backup has been taken yet.';
                }
            }
        } catch (Throwable) {
        }

        return ['recovery_key_configured' => $configured, 'recovery_key_id' => (string) config('edge.backup.recovery_key_id', 'k1'), 'path' => (string) config('edge.backup.path'), 'path_writable' => is_dir((string) config('edge.backup.path')) ? is_writable((string) config('edge.backup.path')) : null, 'retention' => (int) config('edge.backup.retention', 24), 'last' => $last, 'journal' => $this->journal($configured, $problems)];
    }

    /** 0.9.1 K6: the journal (the copy of every offline sale / PIN / till customer outside MySQL). Non-secret. */
    private function journal(bool $keyConfigured, array &$problems): array
    {
        try {
            $status = app(SelfHeal\EdgeJournal::class)->status();
        } catch (Throwable $e) {
            return ['error' => get_class($e)];
        }
        if ($status['enabled'] && ! $status['available'] && $keyConfigured) {
            $problems[] = 'Sales journal is OFF — the backup recovery key is not usable, so offline sales have no copy outside the local database.';
        } elseif ($status['degraded']) {
            $problems[] = 'Sales journal is DEGRADED since ' . (string) $status['degraded_since'] . ' (' . (int) $status['degraded_failures']
                . ' write(s) failed: ' . (string) $status['degraded_reason'] . ') — the next backup re-seeds it from the database.';
        } elseif ($status['available'] && $status['dir_writable'] === false) {
            $problems[] = 'Sales journal folder is not writable: ' . (string) $status['dir'] . '.';
        }

        return $status;
    }

    private function update(array &$problems): array
    {
        $root = (string) (config('edge.update.install_root') ?? '');
        $pointer = null;
        if ($root !== '' && is_file(rtrim($root, "/\\") . DIRECTORY_SEPARATOR . 'current')) {
            $pointer = trim((string) file_get_contents(rtrim($root, "/\\") . DIRECTORY_SEPARATOR . 'current'));
        }
        $publicKey = trim((string) config('edge.update.public_key', '')) !== '';
        if (! $publicKey) {
            $problems[] = 'Update verification key not configured — signed updates cannot be verified.';
        }
        $last = null;
        try {
            if (Schema::connection('tenant')->hasTable('edge_local_updates')) {
                $row = DB::connection('tenant')->table('edge_local_updates')->orderByDesc('id')->first();
                if ($row) {
                    $last = ['from' => $row->from_version, 'to' => $row->to_version, 'result' => (string) $row->result, 'failure_code' => $row->failure_code, 'rollback' => $row->rollback_result, 'completed_at' => (string) $row->completed_at];
                }
            }
        } catch (Throwable) {
        }

        return ['public_key_configured' => $publicKey, 'install_root' => $root !== '' ? $root : null, 'active_version_pointer' => $pointer, 'allow_downgrade' => (bool) config('edge.update.allow_downgrade', false), 'last' => $last];
    }

    private function gateway(array &$problems): array
    {
        $certs = EdgeApplianceLayout::certsDir();
        $cert = $certs ? $certs . DIRECTORY_SEPARATOR . 'server.crt' : null;
        $info = null;
        if ($cert && is_file($cert) && extension_loaded('openssl')) {
            $parsed = @openssl_x509_parse((string) file_get_contents($cert)) ?: [];
            if ($parsed !== []) {
                $validTo = isset($parsed['validTo_time_t']) ? (int) $parsed['validTo_time_t'] : null;
                $info = ['subject' => (string) ($parsed['subject']['CN'] ?? ''), 'san' => (string) ($parsed['extensions']['subjectAltName'] ?? ''), 'valid_to' => $validTo ? date('c', $validTo) : null, 'days_left' => $validTo ? (int) floor(($validTo - time()) / 86400) : null];
                if ($validTo && $validTo - time() < 30 * 86400) {
                    $problems[] = 'Gateway TLS certificate expires within 30 days.';
                }
            }
        }
        $conf = EdgeApplianceLayout::gatewayDir() ? EdgeApplianceLayout::gatewayDir() . DIRECTORY_SEPARATOR . 'nginx.conf' : null;

        return [
            'kind' => (string) config('edge.gateway.kind', 'nginx'),
            'https_port' => (int) config('edge.gateway.https_port', 443),
            'https_listening' => $this->portOpen('127.0.0.1', (int) config('edge.gateway.https_port', 443)),
            'config_present' => $conf !== null && is_file($conf),
            'certificate_present' => $cert !== null && is_file($cert),
            'certificate' => $info,
            'lan_hostname' => (string) config('edge.lan.hostname'),
            'lan_reserved_ip' => config('edge.lan.reserved_ip'),
        ];
    }

    /**
     * 0.9.1 SELF-HEAL — the database's power-cut protection, cheaply: the self-heal's own record in state/authority.json (last
     * check, last heal, broken data kept, its cached service facts), the my.ini durability lines and the kept broken folders.
     * No process is started and no MySQL query is made here. Problems only for what a person should know: a heal that failed or
     * is running, a self-heal task that stopped running, missing durability lines.
     */
    private function integrity(array &$problems): array
    {
        $out = ['self_heal' => null, 'mysql_ini' => null, 'broken_kept' => [], 'kept_snapshots' => null, 'helper' => null];
        try {
            $h = (new \App\Services\Edge\SelfHeal\EdgeSelfHealState(new EdgeAuthorityStateFile()))->heal();
            $facts = is_array($h['facts'] ?? null) ? $h['facts'] : [];
            $out['self_heal'] = [
                'phase' => $h['phase'], 'result' => $h['result'], 'detail' => $h['detail'], 'last_result' => $h['last_result'],
                'last_heal_at' => $h['last_heal_at'], 'attempts' => (int) $h['attempts'], 'next_retry_at' => $h['next_retry_at'],
                'last_check_at' => $h['last_check_at'], 'last_check_result' => is_array($h['last_check']) ? ($h['last_check']['result'] ?? null) : null,
                'last_integrity_at' => $h['last_integrity_at'], 'last_integrity' => is_array($h['last_integrity']) ? ($h['last_integrity']['verdict'] ?? null) : null,
                'writers_stopped' => (bool) $h['writers_stopped'], 'rebuilt_at' => $h['rebuilt_at'] ?? null, 'action_needed' => $h['action_needed'] ?? null,
                'mysql_recovery_configured' => $facts['recovery_configured'] ?? null,
                'fast_startup_off' => $facts['fast_startup_off'] ?? null,
                'facts_checked_at' => $facts['checked_at'] ?? null,
            ];
            foreach ((array) $h['kept'] as $k) {
                $out['broken_kept'][] = ['kind' => $k['kind'] ?? null, 'where' => $k['path'] ?? ($k['schema'] ?? null), 'created_at' => $k['created_at'] ?? null, 'own_data_proven' => (bool) ($k['own_data_proven'] ?? false)];
            }
            if ($h['phase'] === 'failed') {
                $problems[] = 'Database self-repair ' . ($h['result'] === 'unsafe' ? 'stopped to protect unsynced data' : 'failed') . ': ' . $h['detail']
                    . ($h['next_retry_at'] ? ' (retries ' . $h['next_retry_at'] . ')' : ' - a person is needed');
            } elseif ($h['phase'] !== null && $h['phase'] !== 'done') {
                $problems[] = 'The local database is being repaired (' . $h['phase'] . ')' . ($h['result'] === 'waiting' ? ' - waiting: ' . $h['detail'] : '') . '.';
            } elseif (($h['action_needed'] ?? null) !== null && ($h['rebuilt_at'] ?? null) !== null && Carbon::parse((string) $h['rebuilt_at'])->gt(now()->subDays(7))) {
                $problems[] = 'After the database repair on ' . $h['rebuilt_at'] . ': ' . $h['action_needed'];   // shown for a week
            }
            if ($h['last_check_at'] !== null && Carbon::parse((string) $h['last_check_at'])->lt(now()->subMinutes(max(5, (int) config('edge.self_heal.stale_check_minutes', 15))))
                && ($h['phase'] === null || in_array($h['phase'], ['done', 'failed'], true))) {
                // the check writes at most every 5 minutes; 15 minutes of silence = the 2-minute task is not running
                $problems[] = 'The database self-check task has not run since ' . $h['last_check_at'] . '.';
            }
        } catch (Throwable $e) {
            $out['self_heal'] = ['error' => 'state unreadable: ' . mb_substr($e->getMessage(), 0, 120)];
        }
        try {
            $ini = \App\Services\Edge\SelfHeal\EdgeSelfHealContext::iniPath();
            if (is_file($ini) && is_readable($ini)) {
                $a = \App\Services\Edge\SelfHeal\EdgeMySqlIni::analyse((string) file_get_contents($ini), DIRECTORY_SEPARATOR === '\\');
                $missing = array_keys(array_filter($a['lines'], fn ($l) => ! $l['ok']));
                $out['mysql_ini'] = ['path' => $ini, 'durable' => $a['ok'], 'binlog' => $a['binlog'], 'missing' => $missing];
                if ($missing !== []) {
                    $problems[] = 'MySQL is not power-cut safe (my.ini lacks ' . implode(', ', $missing) . ') - run the Bingoo Edge setup (update) once.';
                }
                $inst = \App\Services\Edge\SelfHeal\EdgeMySqlInstance::fromIni($ini, \App\Services\Edge\SelfHeal\EdgeSelfHealContext::serviceName());
                foreach ($inst->brokenFolders() as $dir) {
                    if (! in_array($dir, array_column($out['broken_kept'], 'where'), true)) {
                        $out['broken_kept'][] = ['kind' => 'datadir', 'where' => $dir, 'created_at' => null, 'own_data_proven' => false];
                    }
                }
            }
        } catch (Throwable $e) {
            $out['mysql_ini'] = ['error' => mb_substr($e->getMessage(), 0, 120)];
        }
        $out['helper'] = $this->selfHealHelper($problems);
        try {
            $snaps = app(\App\Services\Edge\SelfHeal\EdgeKeptSnapshotStore::class)->listing();
            $out['kept_snapshots'] = ['count' => count($snaps), 'newest_kept_at' => $snaps[0]['kept_at'] ?? null, 'newest_config_revision' => $snaps[0]['config_revision'] ?? null];
        } catch (Throwable) {
        }

        return $out;
    }

    /**
     * 0.9.1 privilege split — the SYSTEM self-heal helper's own heartbeat (<state dir>\helper\helper-status.json, non-secret). Expected
     * on an installed appliance whose service plan carries the helper; a missing / silent / refusing helper means the database can
     * be checked but not repaired. Reads one small file; asks the helper nothing.
     */
    private function selfHealHelper(array &$problems): ?array
    {
        try {
            $gw = EdgeApplianceLayout::gatewayDir();
            $planFile = $gw !== null ? $gw . DIRECTORY_SEPARATOR . 'service-plan.json' : null;
            $raw = $planFile !== null && is_file($planFile) ? (string) file_get_contents($planFile) : '';
            $plan = json_decode(preg_replace('/^\xEF\xBB\xBF/', '', $raw) ?? $raw, true);
            $expected = is_array($plan) && is_array($plan['self_heal_helper'] ?? null) && DIRECTORY_SEPARATOR === '\\';
            $s = \App\Services\Edge\SelfHeal\EdgeSelfHealHelperClient::fromConfig()->status();
            if (! $expected && $s === null) {
                return null;
            }
            $beat = is_array($s) && isset($s['beat_at']) ? strtotime((string) $s['beat_at']) : false;
            $age = $beat !== false ? max(0, time() - $beat) : null;
            $busy = is_array($s) && ! empty($s['busy']);
            $staleAfter = 60 * max(2, (int) config('edge.self_heal.helper_stale_minutes', 5));
            $running = $age !== null && ($age <= $staleAfter || ($busy && $age <= 1800));   // a long initialise beats only at its start
            $out = ['expected' => $expected, 'running' => $running, 'beat_at' => $s['beat_at'] ?? null, 'age_seconds' => $age,
                'acl_ok' => $s['acl_ok'] ?? null, 'refused' => $s['refused'] ?? null, 'busy' => $s['busy'] ?? null, 'version' => $s['version'] ?? null];
            if ($expected && ! empty($s['refused'])) {
                $problems[] = 'The database self-repair helper refused to run (' . mb_substr((string) $s['refused'], 0, 160) . ') - run the Bingoo Edge setup (update) once as administrator.';
            } elseif ($expected && ! $running) {
                $problems[] = 'The database self-repair helper (' . EdgeSupervisionPlan::SELF_HEAL_HELPER_TASK . ') is not running' . ($out['beat_at'] ? ' since ' . $out['beat_at'] : '')
                    . ' - a broken database is found but not repaired; run the Bingoo Edge setup (update) once as administrator.';
            }

            return $out;
        } catch (Throwable $e) {
            return ['error' => mb_substr($e->getMessage(), 0, 120)];
        }
    }

    // ── helpers ─────────────────────────────────────────────────────────────

    private function overall(?EdgeLocalMeta $meta, array $authority, array $problems): string
    {
        if (! $meta || $meta->runtime_state !== EdgeLocalMeta::STATE_BOOTSTRAPPED) {
            return self::STATUS_NOT_BOUND;
        }
        $state = (string) ($authority['state'] ?? 'standby');
        if ($state === 'local_active') {
            return self::STATUS_LOCAL_ACTIVE;
        }
        if (in_array($state, ['preparing_local', 'handing_back', 'connection_restored'], true)) {
            return self::STATUS_TRANSITION;
        }

        return $problems === [] ? self::STATUS_STANDBY_READY : self::STATUS_DEGRADED;
    }

    private function label(string $status): string
    {
        return match ($status) {
            self::STATUS_STANDBY_READY => 'Ready as warm standby — Cloud is serving this branch',
            self::STATUS_LOCAL_ACTIVE => 'Local Mode active — this Branch Server is serving the branch',
            self::STATUS_TRANSITION => 'Changing over — please wait for the supervisor',
            self::STATUS_DEGRADED => 'Standby with issues — see problems',
            default => 'Not yet set up — installation incomplete',
        };
    }

    private function short(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        $s = (string) $v;

        return strlen($s) > 20 ? substr($s, 0, 16) . '…' : $s;
    }

    /** F-FB4-1: per-backend liveness (HTTP on the backend's own port) + the supervisor's status file. */
    private function webBackends(?EdgeLocalMeta $meta, array &$problems): array
    {
        $bind = (string) config('edge.web.bind', '127.0.0.1');
        $base = (int) config('edge.web.port_base', 8090);
        $rows = [];
        foreach (range(1, max(1, min(8, (int) config('edge.web.workers', 2)))) as $i) {
            $port = $base + $i - 1;
            $listening = $this->portOpen($bind, $port);
            $responding = $listening && $this->httpAlive($bind, $port);
            $status = $this->supervisorStatus($i);
            // F-FB5-1 (0.8.2): a backend that does not answer THIS probe is not "hung" when its supervisor — which watches it
            // continuously — classifies it as busy/slow or still saw a 200 within the busy grace. The supervisor's bounded
            // detection decides "hung"; the health report mirrors that classification instead of inventing its own.
            $supState = (string) ($status['state'] ?? '');
            $recentOk = isset($status['seconds_since_last_ok']) && is_numeric($status['seconds_since_last_ok'])
                && (int) $status['seconds_since_last_ok'] <= EdgeWebBackendSupervisor::BUSY_GRACE_SECONDS;
            $availability = match (true) {
                ! $listening => 'unavailable',
                $responding => 'responding',
                in_array($supState, [EdgeWebBackendSupervisor::CLASS_BUSY, EdgeWebBackendSupervisor::CLASS_HEALTHY, EdgeWebBackendSupervisor::CLASS_STARTING], true) || $recentOk => 'busy',
                default => 'unavailable',
            };
            $rows[] = [
                'worker' => $i,
                'listen' => $bind . ':' . $port,
                'listening' => $listening,
                'responding' => $responding,
                'availability' => $availability,
                'supervisor' => $status,
            ];
            if ($meta) {
                if (! $listening) {
                    $problems[] = "Cashier web backend #{$i} is not listening on {$bind}:{$port}.";
                } elseif (! $responding && $availability === 'unavailable') {
                    $problems[] = "Cashier web backend #{$i} is listening on {$bind}:{$port} but not answering HTTP (supervisor: " . ($supState !== '' ? $supState : 'no status') . ').';
                }
                if ($supState === EdgeWebBackendSupervisor::CLASS_FAILING) {
                    $problems[] = "Cashier web backend #{$i} keeps restarting (" . (int) ($status['restarts_last_10min'] ?? 0) . ' restarts in 10 min; last: ' . (string) ($status['last_restart_reason'] ?? '?') . ').';
                } elseif (in_array($supState, [EdgeWebBackendSupervisor::CLASS_CONFIRMED, EdgeWebBackendSupervisor::CLASS_RESTARTING], true)) {
                    $problems[] = "Cashier web backend #{$i} is being restarted by its supervisor (" . (string) ($status['last_restart_reason'] ?? $supState) . ').';
                }
            }
        }

        return $rows;
    }

    /** GET the backend's own health route with bounded connect/read timeouts; a 200 status line = alive. */
    private function httpAlive(string $host, int $port): bool
    {
        $target = in_array($host, ['0.0.0.0', '::'], true) ? '127.0.0.1' : $host;
        $fp = @fsockopen($target, $port, $errno, $errstr, EdgeWebBackendSupervisor::PROBE_CONNECT_TIMEOUT);
        if (! is_resource($fp)) {
            return false;
        }
        stream_set_timeout($fp, EdgeWebBackendSupervisor::PROBE_READ_TIMEOUT);
        fwrite($fp, 'GET ' . EdgeWebBackendSupervisor::PROBE_PATH . " HTTP/1.0\r\nHost: {$target}:{$port}\r\nConnection: close\r\nUser-Agent: edge-health/probe\r\n\r\n");
        $line = fgets($fp, 256);
        $meta = stream_get_meta_data($fp);
        fclose($fp);

        return $line !== false && ! ($meta['timed_out'] ?? false) && preg_match('#^HTTP/1\.[01] 200\b#', $line) === 1;
    }

    private function supervisorStatus(int $worker): ?array
    {
        $file = EdgeWebBackendSupervisor::statusFileFor($worker);
        if (! is_file($file)) {
            return null;
        }
        $json = json_decode((string) @file_get_contents($file), true);

        return is_array($json) ? array_intersect_key($json, array_flip(['state', 'classification', 'pid', 'restarts', 'restarts_last_10min', 'last_restart_reason', 'last_restart_at', 'last_probe_at', 'last_probe_outcome', 'last_ok_at', 'seconds_since_last_ok', 'busy_ticks', 'consecutive_probe_failures', 'updated_at'])) : null;
    }

    private function portOpen(string $host, int $port): bool
    {
        $fp = @fsockopen($host === '0.0.0.0' ? '127.0.0.1' : $host, $port, $errno, $errstr, 0.25);
        if (is_resource($fp)) {
            fclose($fp);

            return true;
        }

        return false;
    }
}
