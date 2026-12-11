<?php

namespace App\Console\Commands;

use App\Services\Edge\SelfHeal\EdgeHelperMySqlControl;
use App\Services\Edge\SelfHeal\EdgeMySqlControl;
use App\Services\Edge\SelfHeal\EdgeMySqlIni;
use App\Services\Edge\SelfHeal\EdgeSelfHealHelperUnavailable;
use App\Services\Edge\SelfHeal\EdgeSelfHealContext;
use App\Services\Edge\SelfHeal\EdgeSelfHealDb;
use App\Services\Edge\SelfHeal\EdgeSelfHealIntegrityProbe;
use App\Services\Edge\SelfHeal\EdgeSelfHealService;
use App\Support\EdgeRuntime;
use Illuminate\Console\Command;
use PDOException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL (W3) — the Branch Server checks its own database and rebuilds it when it is broken.
 *
 *   edge:local:self-heal --if-needed       the 2-minute task (LOCAL SERVICE; privileged steps go to the SYSTEM helper): exits in
 *                                          seconds when healthy; repairs when needed
 *   edge:local:self-heal --check-only      detect only, change nothing (exit 2 = a repair is needed)
 *   edge:local:self-heal --force-check     the installer: a full CHECK TABLE now, repair if it fails (before the schema upgrade)
 *   edge:local:self-heal --force           an operator: rebuild now even if everything looks fine (own-data safety still applies)
 *   edge:local:self-heal --ensure-durability   the installer: put the power-cut durability lines into my.ini, restart MySQL once
 *
 * Exit codes: 0 healthy / healed / nothing to do, 1 failed / unsafe, 2 repair needed (--check-only or no MySQL control),
 * 3 busy (another heal runs) or waiting for a retry. Output is non-secret (no password, key or token, ever).
 */
class EdgeLocalSelfHealCommand extends Command
{
    protected $signature = 'edge:local:self-heal
        {--if-needed : Check quickly; repair only when the local database is broken (the 2-minute task)}
        {--check-only : Detect only; never change anything}
        {--force : Rebuild the local database now (an operator decision)}
        {--force-check : Run the full integrity check now and repair if it fails (the installer)}
        {--ensure-durability : Put the durability lines into the MySQL option file and restart MySQL once if it changed}
        {--integrity-probe : (internal) CHECK TABLE in this child process and print the verdict}
        {--json : Print the result as JSON}';

    protected $description = 'Check the Branch Server database after a power cut and rebuild it when it is broken (0.9.1 self-heal).';

    public function handle(): int
    {
        if (! EdgeRuntime::isBranchServer()) {
            $this->error('edge:local:self-heal only applies to a Branch Server (APP_ROLE=branch_server).');

            return self::FAILURE;
        }
        if ($this->option('integrity-probe')) {
            return $this->integrityProbe();
        }
        if ($this->option('ensure-durability')) {
            return $this->ensureDurability();
        }
        $modes = array_filter(['force' => $this->option('force'), 'force_check' => $this->option('force-check'), 'check_only' => $this->option('check-only')]);
        if (count($modes) > 1) {
            $this->error('Use only one of --force, --force-check and --check-only.');

            return self::INVALID;
        }
        $mode = array_key_first($modes) ?? EdgeSelfHealService::MODE_IF_NEEDED;

        $service = new EdgeSelfHealService(EdgeSelfHealContext::fromConfig());
        $result = $service->run(['mode' => $mode]);

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $line = 'self-heal: ' . $result['result'] . ($result['phase'] ? ' (phase ' . $result['phase'] . ')' : '') . ($result['detail'] ? ' - ' . $result['detail'] : '');
            $result['exit_code'] === 0 ? $this->info($line) : $this->warn($line);
            foreach ($result['findings'] ?? [] as $f) {
                $this->line('  - ' . $f['what'] . ': ' . $f['detail']);
            }
        }

        return (int) $result['exit_code'];
    }

    /** The child half of EdgeSelfHealIntegrityProbe::check(): one connection, CHECK TABLE, a JSON verdict on stdout. */
    private function integrityProbe(): int
    {
        $db = new EdgeSelfHealDb();
        try {
            $pdo = $db->connect(true, 5);
        } catch (PDOException $e) {
            $errno = EdgeSelfHealDb::errno($e);
            $this->line(json_encode(['results' => [['table' => '*', 'status' => in_array($errno, EdgeSelfHealDb::LOST_CONNECTION, true) ? 'lost' : 'error', 'msg' => 'connect errno ' . $errno]], 'detail' => 'could not connect (' . EdgeSelfHealDb::classify($errno, $e->getMessage()) . ')']));

            return self::SUCCESS;
        }
        $results = EdgeSelfHealIntegrityProbe::runChecks($pdo, EdgeSelfHealIntegrityProbe::tables());
        $this->line(json_encode(['results' => $results, 'verdict' => EdgeSelfHealIntegrityProbe::verdict($results)], JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }

    /** --ensure-durability: the attended installer (elevated) makes my.ini power-cut safe; MySQL restarts once if it changed. */
    private function ensureDurability(): int
    {
        $ctx = EdgeSelfHealContext::fromConfig();
        $ini = EdgeSelfHealContext::iniPath();
        $out = ['ini' => $ini, 'changed' => false, 'missing_before' => [], 'restarted' => false, 'result' => 'ok', 'detail' => null];
        if ($ctx->mysql instanceof EdgeHelperMySqlControl) {
            // not elevated (LOCAL SERVICE): my.ini belongs to the administrators - the SYSTEM helper edits it (mysql.ensure_durability)
            try {
                $r = $ctx->mysql->ensureDurability();
            } catch (EdgeSelfHealHelperUnavailable $e) {
                $out['result'] = 'waiting';
                $out['detail'] = mb_substr($e->getMessage(), 0, 190);

                return $this->finishDurability($out, 3);
            }
            $out = array_merge($out, ['changed' => $r['changed'], 'missing_before' => $r['missing_before'], 'restarted' => $r['restarted'],
                'result' => $r['ok'] ? 'ok' : 'error', 'detail' => $r['error'], 'via' => 'helper']);

            return $this->finishDurability($out, $r['ok'] ? self::SUCCESS : self::FAILURE);
        }
        try {
            if (! is_file($ini)) {
                $out['result'] = 'skipped';
                $out['detail'] = 'no MySQL option file at this path';

                return $this->finishDurability($out, self::SUCCESS);
            }
            if ($ctx->instance === null) {
                throw new \RuntimeException((string) $ctx->instanceProblem);
            }
            $ctx->instance->assertRepairable($ctx->db->port());   // never the shared developer MySQL's option file
            $text = (string) file_get_contents($ini);
            $out['missing_before'] = array_keys(array_filter(EdgeMySqlIni::analyse($text, DIRECTORY_SEPARATOR === '\\')['lines'], fn ($l) => ! $l['ok']));
            $applied = EdgeMySqlIni::applyDurability($text, DIRECTORY_SEPARATOR === '\\');
            if ($applied['error'] !== null) {
                $out['result'] = 'refused';
                $out['detail'] = $applied['error'];

                return $this->finishDurability($out, self::FAILURE);
            }
            $next = $applied['content'];
            if ($applied['changed']) {
                @copy($ini, $ini . '.before-durability-' . date('YmdHis'));
                if (file_put_contents($ini . '.tmp', $next) === false || ! @rename($ini . '.tmp', $ini)) {
                    throw new \RuntimeException('could not write ' . $ini);
                }
                $out['changed'] = true;
                if ($ctx->mysql->mode() !== 'none' && $ctx->mysql->state() === EdgeMySqlControl::RUNNING) {
                    $out['restarted'] = $ctx->mysql->stop(180) && $ctx->mysql->start(180);
                    if (! $out['restarted']) {
                        $out['result'] = 'restart_failed';
                        $out['detail'] = 'my.ini updated but MySQL did not restart cleanly';

                        return $this->finishDurability($out, self::FAILURE);
                    }
                }
            }
        } catch (Throwable $e) {
            $out['result'] = 'error';
            $out['detail'] = mb_substr($e->getMessage(), 0, 190);

            return $this->finishDurability($out, self::FAILURE);
        }

        return $this->finishDurability($out, self::SUCCESS);
    }

    private function finishDurability(array $out, int $code): int
    {
        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_UNESCAPED_SLASHES));
        } else {
            $this->line('durability: ' . $out['result'] . ($out['changed'] ? ' (my.ini updated: ' . implode(', ', $out['missing_before']) . ($out['restarted'] ? '; MySQL restarted' : '') . ')' : ' (no change)') . ($out['detail'] ? ' - ' . $out['detail'] : ''));
        }

        return $code;
    }
}
