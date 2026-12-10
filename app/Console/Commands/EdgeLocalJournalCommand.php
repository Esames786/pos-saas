<?php

namespace App\Console\Commands;

use App\Services\Edge\SelfHeal\EdgeJournal;
use App\Services\Edge\SelfHeal\EdgeOwnDataRecovery;
use App\Support\EdgeLocalDatabase;
use App\Support\EdgeRuntime;
use Illuminate\Console\Command;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — K6 journal upkeep (the encrypted copy of offline sales / PINs / till customers outside MySQL).
 *
 *   php artisan edge:local:journal                 status (non-secret)
 *   php artisan edge:local:journal --checkpoint    seed / re-seed the journal from the database (install wizard, after a heal)
 *   php artisan edge:local:journal --compact       atomic compaction now (drops acknowledged events, keeps latest state)
 *   php artisan edge:local:journal --maintain      what the hourly backup runs: re-seed when needed, compact when due
 *
 * Branch Server only, CLI-allowlisted. Never prints entry contents or key material.
 */
class EdgeLocalJournalCommand extends Command
{
    protected $signature = 'edge:local:journal {--checkpoint : append a full checkpoint from the database}
        {--compact : compact the journal now}
        {--maintain : checkpoint when needed + compact when due}
        {--json : JSON output}';

    protected $description = 'K6 sales journal: status, checkpoint, compaction.';

    public function handle(EdgeJournal $journal): int
    {
        if (! EdgeRuntime::isBranchServer()) {
            $this->error('edge:local:journal only runs on a Branch Server (APP_ROLE=branch_server).');

            return self::FAILURE;
        }
        EdgeLocalDatabase::useAsTenantConnection();

        $result = ['action' => 'status'];
        try {
            if ($this->option('checkpoint')) {
                $result = ['action' => 'checkpoint', 'result' => $journal->checkpointFromDb()];
            } elseif ($this->option('compact')) {
                $result = ['action' => 'compact', 'result' => $journal->compact()];
            } elseif ($this->option('maintain')) {
                $result = ['action' => 'maintain', 'result' => $journal->maintain()];
            }
        } catch (Throwable $e) {
            $this->error('Journal ' . $result['action'] . ' failed: ' . mb_substr($e->getMessage(), 0, 300));

            return self::FAILURE;
        }
        $result['status'] = $journal->status();
        try {
            $result['unsynced_events'] = app(EdgeOwnDataRecovery::class)->unsyncedEventCount();
        } catch (Throwable) {
            $result['unsynced_events'] = null;
        }

        if ($this->option('json')) {
            $this->line((string) json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }
        $s = $result['status'];
        $this->info('Sales journal: ' . (! $s['enabled'] ? 'disabled' : (! $s['available'] ? 'OFF (no usable recovery key)' : ($s['degraded'] ? 'DEGRADED' : 'OK'))));
        $this->line('  folder            ' . $s['dir']);
        $this->line('  size              ' . $s['size_bytes'] . ' bytes');
        $this->line('  last checkpoint   ' . ($s['last_checkpoint_at'] ?? 'never'));
        $this->line('  last compaction   ' . ($s['last_compacted_at'] ?? 'never'));
        $this->line('  unsynced events   ' . ($result['unsynced_events'] ?? 'unknown'));
        if ($s['degraded']) {
            $this->warn('  degraded since ' . $s['degraded_since'] . ' (' . $s['degraded_failures'] . ' failed write(s)): ' . $s['degraded_reason']);
        }
        if ($result['action'] !== 'status') {
            $this->line('  ' . $result['action'] . ': ' . json_encode($result['result'], JSON_UNESCAPED_SLASHES));
        }

        return self::SUCCESS;
    }
}
