<?php

namespace App\Services\Edge;

use App\Support\EdgeConsoleBoundary;
use App\Support\EdgeRuntime;
use RuntimeException;

/**
 * OFFLINE EDGE PRODUCTIZATION (J) + PACKAGING (P4) — the deterministic supervision plan for the Branch Server appliance.
 *
 * One source of truth for WHICH long-running / periodic processes the appliance runs and under WHAT policy,
 * so the Windows Scheduled Task installers (scripts/edge) and the contract tests agree. It emits data, not
 * side effects; the PowerShell scripts render it. Policy, locked:
 *
 *   - branch_server ONLY — a Cloud host supervises nothing here (fail closed);
 *   - every task runs an EDGE-ALLOWLISTED artisan command — a Cloud command can never be scheduled;
 *   - least privilege — a restricted service account, NON-elevated, NEVER SYSTEM (0.9.1: the one exception is the self-heal
 *     HELPER, selfHealHelper(), described separately: Windows PowerShell + one admin-only script, no PHP, allowlisted actions);
 *   - one logical instance — the print worker via its singleton heartbeat row, the sync sender via the
 *     outbox SKIP-LOCKED lease, backup via its single-writer file lock, the authority worker via its DB
 *     singleton, each web backend via its own loopback listen port (so a duplicate task run is safe);
 *   - boot start + bounded restart, and a bounded DB-startup wait so a worker that boots before MariaDB
 *     retries instead of crash-looping;
 *   - no secret ever appears on a command line (the command is just php + artisan + the command name).
 *
 * P4 adds the WEB RUNTIME: N loopback PHP backends (edge:local:serve --worker=N, one task each) fronted by the
 * ONE non-artisan supervised process, the TLS gateway (nginx) that owns the LAN listener. The gateway is
 * described separately by gateway() so the artisan-only invariant of tasks() stays provable.
 */
class EdgeSupervisionPlan
{
    /** A heartbeat/behaviour the appliance's workers already implement; named here for the contract tests. */
    public const SINGLETON_HEARTBEAT = 'singleton_heartbeat';   // print worker (EdgeLocalPrintWorkerSupervisor)
    public const SINGLETON_OUTBOX_LEASE = 'outbox_lease';       // sync sender (SKIP LOCKED)
    public const SINGLETON_BACKUP_LOCK = 'backup_lock';         // backup (flock)
    public const SINGLETON_AUTHORITY_WORKER = 'authority_worker_heartbeat'; // Q authority worker (DB singleton + liveness heartbeat)
    public const SINGLETON_LISTEN_PORT = 'listen_port';         // P4 web backend / gateway: the OS grants a port to one process only
    public const SINGLETON_AUTO_UPDATE_LOCK = 'auto_update_lock'; // EDGE 0.9: the signed auto-updater (file lock in the work dir)
    public const SINGLETON_HEARTBEAT_LOOP = 'heartbeat_loop_lock'; // 0.9.1 W1: the heartbeat loop (K3 state file, works with the DB down)
    public const SINGLETON_SELF_HEAL_LOCK = 'self_heal_lock';      // 0.9.1 W3: one heal at a time (<state dir>/selfheal.lock)

    public const GATEWAY_TASK = 'BingooEdgeGateway';
    public const WEB_TASK_PREFIX = 'BingooEdgeWeb';
    public const UPDATER_TASK = 'BingooEdgeUpdater';
    public const HEARTBEAT_TASK = 'BingooEdgeHeartbeat';
    public const SELF_HEAL_TASK = 'BingooEdgeSelfHeal';
    public const SELF_HEAL_HELPER_TASK = 'BingooEdgeSelfHealHelper';
    public const SELF_HEAL_HELPER_SCRIPT = 'Invoke-EdgeSelfHealHelper.ps1';
    public const MYSQL_SERVICE = 'BingooEdgeMySQL';

    /** sc.exe failure actions for the Edge MySQL service: restart after 5 s, 10 s, 30 s; the count resets after a day. */
    public const MYSQL_FAILURE_RESET_SECONDS = 86400;
    public const MYSQL_FAILURE_ACTIONS = 'restart/5000/restart/10000/restart/30000';

    /**
     * 0.9.3 KEEP-ALIVE (Sandbox R3r, 13 Dec 2026): after a REAL power cut + boot the authority and print workers ended at once
     * (exit 0, the old worker's heartbeat still looked fresh) and nothing started them until the next boot - the task's
     * "restart on failure" acts only on a non-zero exit. Every continuous task now repeats its start: a no-op while it runs
     * (IgnoreNew), back within N minutes when it has ended (by then the old heartbeat is stale, 90 s, so the slot is taken over).
     * The heartbeat loop every minute: it is what keeps the Cloud from fencing the branch (150 s).
     */
    public const KEEPALIVE_MINUTES = 2;
    public const HEARTBEAT_KEEPALIVE_MINUTES = 1;

    private const SERVICE_ACCOUNT = 'NT AUTHORITY\\LOCAL SERVICE';
    private const SYSTEM_ACCOUNT = 'NT AUTHORITY\\SYSTEM';

    /**
     * @return array<int,array<string,mixed>> the supervised artisan tasks (deterministic order).
     */
    public function tasks(string $phpPath, string $appRoot): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('SUPERVISION_NOT_BRANCH_SERVER: only a Branch Server supervises Edge workers.');
        }
        $appRoot = rtrim($appRoot, "/\\");
        $artisan = $appRoot . DIRECTORY_SEPARATOR . 'artisan';

        $tasks = [];
        // P4 — the web runtime: one loopback PHP backend per task; the gateway load-balances across them.
        for ($i = 1; $i <= $this->webWorkers(); $i++) {
            $tasks[] = $this->task(self::WEB_TASK_PREFIX . $i, 'edge:local:serve', $phpPath, $artisan, $appRoot, [
                'trigger' => 'at_startup', 'kind' => 'continuous', 'keepalive_minutes' => self::KEEPALIVE_MINUTES, 'singleton' => self::SINGLETON_LISTEN_PORT,
                'extra_arguments' => '--worker=' . $i,
                'listen' => (string) config('edge.web.bind', '127.0.0.1') . ':' . $this->webPort($i),
            ]);
        }
        $tasks[] = $this->task('BingooEdgePrintWorker', 'edge:local:print-worker', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'continuous', 'keepalive_minutes' => self::KEEPALIVE_MINUTES, 'singleton' => self::SINGLETON_HEARTBEAT,
        ]);
        $tasks[] = $this->task('BingooEdgeSyncSender', 'edge:local:sync-send', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'periodic', 'repeat_minutes' => 2, 'singleton' => self::SINGLETON_OUTBOX_LEASE,
        ]);
        // Q — the ONE authority worker: heartbeat at the configured interval, connection state machine, warm
        // standby freshness, outbox drain + reconciliation while local. Continuous, single instance (DB singleton
        // with liveness heartbeat), cooperative stop, secrets from config only.
        $tasks[] = $this->task('BingooEdgeAuthorityWorker', 'edge:local:authority-worker', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'continuous', 'keepalive_minutes' => self::KEEPALIVE_MINUTES, 'singleton' => self::SINGLETON_AUTHORITY_WORKER,
        ]);
        // 0.9.1 W1 — the HEARTBEAT LOOP on its own clock, from <state dir>/authority.json: keeps telling the Cloud the truth
        // ("healing", "local_active", ...) with the local database down. It never waits for MySQL (startup_db_retry false) and keeps
        // running through a self-heal and an update (Update-EdgeAppliance / EdgeWriterTaskControl exclude it from their stops).
        $tasks[] = $this->task(self::HEARTBEAT_TASK, 'edge:local:heartbeat-loop', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'continuous', 'keepalive_minutes' => self::HEARTBEAT_KEEPALIVE_MINUTES, 'singleton' => self::SINGLETON_HEARTBEAT_LOOP, 'startup_db_retry' => false,
        ]);
        // 0.9.1 W3 — the SELF-HEAL check/repair at boot and every 2 minutes, as the same LOCAL SERVICE account (privilege split):
        // every privileged step (MySQL service, data folder, writer tasks) is a request to the SYSTEM helper, selfHealHelper().
        // Never waits for MySQL (a broken MySQL is what it is for); a repair may take long, a healthy check takes seconds.
        $tasks[] = $this->task(self::SELF_HEAL_TASK, 'edge:local:self-heal', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'periodic', 'repeat_minutes' => 2, 'singleton' => self::SINGLETON_SELF_HEAL_LOCK,
            'startup_db_retry' => false, 'extra_arguments' => '--if-needed', 'execution_limit_minutes' => 180,
        ]);
        $tasks[] = $this->task('BingooEdgeBackup', 'edge:local:backup', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'periodic', 'repeat_minutes' => 60, 'singleton' => self::SINGLETON_BACKUP_LOCK,
        ]);
        // EDGE 0.9 (stream B) — the signed AUTO-UPDATER: checks the Cloud (K6), verifies + stages a newer signed package, and applies it
        // ONLY in standby with an empty outbox, inside the owner's maintenance window or on an explicit "Update now" (then health +
        // rollback). Same least-privilege principal as every task; periodic (Win10-safe repetition is rendered by Register-EdgeServices).
        $tasks[] = $this->task(self::UPDATER_TASK, 'edge:local:auto-update', $phpPath, $artisan, $appRoot, [
            'trigger' => 'at_startup', 'kind' => 'periodic', 'repeat_minutes' => max(5, (int) config('edge.auto_update.check_interval_minutes', 15)), 'singleton' => self::SINGLETON_AUTO_UPDATE_LOCK,
        ]);

        // Defence-in-depth: nothing but an Edge-allowlisted command may ever be scheduled on the appliance.
        foreach ($tasks as $t) {
            if (! EdgeConsoleBoundary::isAllowed($t['artisan_command'])) {
                throw new RuntimeException('SUPERVISION_COMMAND_DENIED: ' . $t['artisan_command'] . ' is not Edge-allowlisted.');
            }
        }

        return $tasks;
    }

    /**
     * P4 — the ONE non-artisan supervised process: the TLS gateway (nginx) owning the LAN listener. Same
     * least-privilege / boot-start / bounded-restart policy as the artisan tasks; its configuration file is
     * rendered by renderGatewayConfig() into the data root (never inside the versioned runtime).
     */
    public function gateway(string $gatewayExe, string $dataRoot): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('SUPERVISION_NOT_BRANCH_SERVER: only a Branch Server supervises Edge workers.');
        }
        $dataRoot = rtrim($dataRoot, "/\\");
        $prefix = $dataRoot . DIRECTORY_SEPARATOR . 'gateway';

        return [
            'name' => self::GATEWAY_TASK,
            'kind_of_process' => 'gateway',
            'executable' => $gatewayExe,
            // nginx: -p prefix (logs/temp under the data root), -c the rendered config. No secret on the command line —
            // the certificate/key are FILES referenced from the config, ACL-restricted to the service account.
            'arguments' => '-p "' . $prefix . '" -c "' . $prefix . DIRECTORY_SEPARATOR . 'nginx.conf"',
            'working_directory' => $prefix,
            'config_path' => $prefix . DIRECTORY_SEPARATOR . 'nginx.conf',
            'principal' => self::SERVICE_ACCOUNT,
            'run_level' => 'limited',
            'logon_type' => 'service_account',
            'trigger' => 'at_startup',
            'kind' => 'continuous',
            'keepalive_minutes' => self::KEEPALIVE_MINUTES,
            'restart_count' => 999,
            'restart_interval_minutes' => 1,
            'start_when_available' => true,
            'singleton' => self::SINGLETON_LISTEN_PORT,
            'listen' => '0.0.0.0:' . (int) config('edge.gateway.https_port', 443),
            'redirect_listen' => '0.0.0.0:' . (int) config('edge.gateway.http_port', 80),
            'stop' => 'signal',            // nginx -s quit (graceful: finishes in-flight requests)
            'stop_arguments' => '-p "' . $prefix . '" -c "' . $prefix . DIRECTORY_SEPARATOR . 'nginx.conf" -s quit',
        ];
    }

    /**
     * 0.9.1 W3 (privilege split) — the SELF-HEAL HELPER: the ONE task that runs as SYSTEM. It runs no PHP and nothing from a
     * folder the service account can write: only Windows PowerShell (System32) with ONE pure-ASCII script the attended installer
     * copies into <install root>\selfheal (SYSTEM + Administrators full, everyone else read) next to a helper.json of fixed paths.
     * The 2-minute self-heal task (LOCAL SERVICE, in tasks()) asks it, through request/response files in <data root>\state\helper,
     * for an ALLOWLISTED action only (MySQL service status/start/stop, data folder move-aside/initialise/prune, my.ini durability,
     * writer tasks stop/start); no path, command or argument travels in a request. Described separately (like the gateway) so the
     * worker invariant of tasks() - LOCAL SERVICE, non-elevated, never SYSTEM - stays provable.
     *
     * @param  list<array<string,mixed>>  $tasks  tasks() of the same plan: the writer task names the helper may stop/start
     */
    public function selfHealHelper(string $installRoot, string $dataRoot, array $tasks): array
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new RuntimeException('SUPERVISION_NOT_BRANCH_SERVER: only a Branch Server supervises Edge workers.');
        }
        $installRoot = rtrim($installRoot, "/\\");
        $dataRoot = rtrim($dataRoot, "/\\");
        $dir = $installRoot . '\\selfheal';
        $script = $dir . '\\' . self::SELF_HEAL_HELPER_SCRIPT;
        $keep = ['edge:local:serve', 'edge:local:heartbeat-loop', 'edge:local:self-heal'];
        $writers = [];
        foreach ($tasks as $t) {
            if (! in_array((string) ($t['artisan_command'] ?? ''), $keep, true)) {
                $writers[] = (string) $t['name'];
            }
        }

        return [
            'name' => self::SELF_HEAL_HELPER_TASK,
            'kind_of_process' => 'powershell',
            'install_dir' => $dir,
            'script' => $script,
            'executable' => 'powershell.exe',   // Register-EdgeServices renders %SystemRoot%\System32\WindowsPowerShell\v1.0\powershell.exe
            'arguments' => '-NoProfile -NonInteractive -ExecutionPolicy Bypass -File "' . $script . '"',
            'working_directory' => $dir,
            'principal' => self::SYSTEM_ACCOUNT,
            'run_level' => 'highest',
            'logon_type' => 'service_account',
            'trigger' => 'at_startup',
            'kind' => 'continuous',
            'keepalive_minutes' => self::KEEPALIVE_MINUTES,
            'restart_count' => 999,
            'restart_interval_minutes' => 1,
            'start_when_available' => true,
            'singleton' => 'helper_single_instance',   // MultipleInstances IgnoreNew + the script's own exclusive helper.lock
            'listen' => null,
            'stop' => 'task',
            // helper.json: written by the ELEVATED installer from appliance.json (data root) + these names, never read from a
            // service-account-writable file at run time. my.ini / basedir / datadir come from the MySQL service's own ImagePath.
            'config' => [
                'v' => 1,
                'data_root' => $dataRoot,
                'ipc_dir' => $dataRoot . '\\state\\helper',
                'mysql_service' => (string) config('edge.self_heal.mysql_service', self::MYSQL_SERVICE),
                'appliance_env' => $dataRoot . '\\config\\appliance.env',
                'selfheal_env' => $dataRoot . '\\config\\selfheal.env',
                'writer_tasks' => $writers,
                'keep_broken' => max(1, min(10, (int) config('edge.self_heal.keep_broken', 2))),
                'poll_ms' => 1500,
            ],
        ];
    }

    /**
     * 0.9.1 W6 — power-cut hardening the ATTENDED (elevated) installer applies; data only, rendered by Register-EdgeServices.ps1.
     * The auto-updater (LOCAL SERVICE) can apply none of it and never tries.
     */
    public function hardening(): array
    {
        return [
            'mysql_service' => [
                'name' => (string) config('edge.self_heal.mysql_service', self::MYSQL_SERVICE),
                'failure_reset_seconds' => self::MYSQL_FAILURE_RESET_SECONDS,
                'failure_actions' => self::MYSQL_FAILURE_ACTIONS,
                'failure_flag' => 1,   // also restart after a non-crash stop with an error exit
            ],
            // Windows "Fast Startup" hibernates the kernel instead of shutting down: services do not get a clean restart.
            'fast_startup_off' => true,
            'requires_elevation' => true,
        ];
    }

    /**
     * The gateway configuration (nginx). TLS on the LAN with the branch-CA server certificate (PEM files under
     * <dataRoot>/certs), HTTP → HTTPS redirect only, proxy to the loopback PHP backends (least_conn), the
     * forwarded-proto header so the app sees HTTPS, and generous upload/timeout limits for the POS pages.
     */
    public function renderGatewayConfig(string $dataRoot, string $appRoot): string
    {
        $dataRoot = rtrim(str_replace('\\', '/', $dataRoot), '/');
        $appRoot = rtrim(str_replace('\\', '/', $appRoot), '/');
        $bind = (string) config('edge.web.bind', '127.0.0.1');
        $upstreams = '';
        for ($i = 1; $i <= $this->webWorkers(); $i++) {
            $upstreams .= "        server {$bind}:{$this->webPort($i)} max_fails=3 fail_timeout=5s;\n";
        }
        $https = (int) config('edge.gateway.https_port', 443);
        $http = (int) config('edge.gateway.http_port', 80);
        $host = (string) config('edge.lan.hostname', 'bingoo-edge.local');
        // F-2: a branch on a non-443 HTTPS port (e.g. 8443) must keep the port in the redirect, or the browser lands on :443.
        $redirectHost = $https === 443 ? '$host' : '$host:' . $https;

        return <<<NGINX
# Bingoo Edge — Branch Server TLS gateway (rendered by `edge:local:service-plan`; do not hand-edit — re-render).
# LAN listener: HTTPS {$https} with the branch-CA server certificate. HTTP {$http} only redirects.
# Upstream: the supervised loopback PHP backends (BingooEdgeWebN). No plain HTTP as normal mode.
worker_processes 1;
error_log logs/gateway-error.log warn;
pid       logs/gateway.pid;
events { worker_connections 512; }
http {
    include       mime.types;   # copied beside this file by edge:local:service-plan --write-gateway-config
    default_type  application/octet-stream;
    access_log    logs/gateway-access.log combined;
    sendfile      on;
    server_tokens off;
    client_max_body_size 32m;
    upstream bingoo_edge_web {
        least_conn;
{$upstreams}    }
    server {
        listen {$http};
        server_name {$host} _;
        return 301 https://{$redirectHost}\$request_uri;
    }
    server {
        listen {$https} ssl http2;
        server_name {$host} _;
        ssl_certificate     "{$dataRoot}/certs/server.crt";
        ssl_certificate_key "{$dataRoot}/certs/server.key";
        ssl_protocols       TLSv1.2 TLSv1.3;
        ssl_prefer_server_ciphers on;
        add_header Strict-Transport-Security "max-age=31536000" always;
        location / {
            proxy_pass         http://bingoo_edge_web;
            proxy_http_version 1.1;
            proxy_set_header   Connection "";
            proxy_set_header   Host              \$host;
            proxy_set_header   X-Real-IP         \$remote_addr;
            proxy_set_header   X-Forwarded-For   \$proxy_add_x_forwarded_for;
            proxy_set_header   X-Forwarded-Proto https;
            proxy_set_header   X-Forwarded-Host  \$host;
            proxy_set_header   X-Forwarded-Port  {$https};
            proxy_read_timeout 120s;
            proxy_connect_timeout 5s;
            proxy_next_upstream error timeout http_502 http_503;
        }
    }
}
NGINX;
    }

    public function webWorkers(): int
    {
        return max(1, min(8, (int) config('edge.web.workers', 2)));
    }

    public function webPort(int $worker): int
    {
        return (int) config('edge.web.port_base', 8090) + max(1, $worker) - 1;
    }

    private function task(string $name, string $command, string $phpPath, string $artisan, string $appRoot, array $policy): array
    {
        $extra = isset($policy['extra_arguments']) && $policy['extra_arguments'] !== '' ? ' ' . $policy['extra_arguments'] : '';

        return [
            'name' => $name,
            'kind_of_process' => 'artisan',
            'artisan_command' => $command,
            'executable' => $phpPath,
            // The ONLY arguments are the artisan entrypoint + the command name (+ a non-secret worker index) — never a secret/credential.
            'arguments' => '"' . $artisan . '" ' . $command . $extra,
            'working_directory' => $appRoot,
            'principal' => self::SERVICE_ACCOUNT,
            'run_level' => 'limited',      // NON-elevated
            'logon_type' => 'service_account',
            'trigger' => $policy['trigger'],
            'kind' => $policy['kind'],
            'repeat_minutes' => $policy['repeat_minutes'] ?? null,
            // 0.9.3: a continuous task is started again every N minutes when it has ENDED (IgnoreNew: no-op while it runs).
            'keepalive_minutes' => $policy['keepalive_minutes'] ?? null,
            'restart_count' => 999,
            'restart_interval_minutes' => 1,
            'start_when_available' => true,
            'singleton' => $policy['singleton'],
            'listen' => $policy['listen'] ?? null,
            'startup_db_retry' => $policy['startup_db_retry'] ?? true,     // bounded wait for MariaDB before giving up (task restarts)
            // 0.8.3 (F-1): the bounded, CLASSIFIED wait the worker performs itself (EdgeLocalDbReadiness); an installer that
            // wants an explicit pre-step can run `edge:local:wait-db --timeout=<this>` with the same budget.
            'startup_db_wait_seconds' => (int) config('edge.workers.db_startup_wait_seconds', 180),
            'startup_db_wait_command' => 'edge:local:wait-db',
            'stop' => 'cooperative',        // graceful stop first, never a hard kill that orphans a lease
        ] + (isset($policy['execution_limit_minutes']) ? ['execution_limit_minutes' => (int) $policy['execution_limit_minutes']] : []);
    }
}
