<?php

namespace App\Services\Edge\SelfHeal;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Database\DetectsLostConnections;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — read many tables of a possibly-broken local database, one table at a time, so ONE unreadable
 * table never aborts the others (10 Dec 2026: the hourly backup read the broken `sales_orders` and died with it).
 *
 * Shared by the encrypted backup (EdgeBackupService::snapshot) and the K9 heal capture (EdgeOwnDataRecovery):
 *  - all reads run inside ONE repeatable-read transaction (a consistent snapshot while the DB is healthy). A read inside a
 *    transaction is never silently re-run by Laravel's lost-connection retry — a query that crashes mysqld is not sent twice;
 *  - a table whose read fails is recorded in `unreadable` (table => short error) and skipped;
 *  - a failure that killed the connection (server gone away / lost / crashed) is reported, the connection is re-opened
 *    (bounded wait) and the remaining tables are read in a NEW snapshot (`consistent` becomes false). When the server does
 *    not come back, every remaining table is recorded unreadable (`db_down`) and the reader returns what it has;
 *  - `corruption` lists the tables whose failure was NOT a transient lock/interrupt error — the signal a backup uses to
 *    write the K5 `heal.request`.
 *
 * Never logs row data; error texts are cut to 300 characters.
 */
class EdgeTolerantTableReader
{
    use DetectsLostConnections;

    /** MySQL errors that mean "busy right now", never "broken": lock wait, deadlock, NOWAIT, interrupted. */
    public const TRANSIENT_ERRNOS = [1205, 1213, 3572, 1317];

    public function __construct(
        private readonly string $connection = 'tenant',
        private readonly int $reconnectTries = 5,
        private readonly int $reconnectSleepMs = 1000,
    ) {
    }

    /**
     * @param  array<string, null|Closure(\Illuminate\Database\Query\Builder): mixed>  $plan  table => optional filter (applied to the query)
     * @return array{tables: array<string, list<array<string,mixed>>>, counts: array<string,int>, unreadable: array<string,string>, corruption: list<string>, missing: list<string>, consistent: bool, db_down: bool}
     */
    public function read(array $plan): array
    {
        $tables = [];
        $counts = [];
        $unreadable = [];
        $corruption = [];
        $missing = [];
        $consistent = true;
        $dbDown = false;

        $conn = $this->open();
        if ($conn === null) {
            foreach (array_keys($plan) as $table) {
                $unreadable[$table] = 'db_down: the local database is not reachable';
                $corruption[] = $table;
            }

            return ['tables' => [], 'counts' => [], 'unreadable' => $unreadable, 'corruption' => $corruption, 'missing' => [], 'consistent' => false, 'db_down' => true];
        }
        $this->begin($conn);

        foreach ($plan as $table => $filter) {
            if ($dbDown) {
                $unreadable[$table] = 'db_down: the local database did not come back';
                $corruption[] = $table;
                continue;
            }
            try {
                if (! $conn->getSchemaBuilder()->hasTable($table)) {
                    $missing[] = $table;
                    continue;
                }
                $rows = $this->readRows($conn, $table, $filter);
                $tables[$table] = $rows;
                $counts[$table] = count($rows);
            } catch (Throwable $e) {
                $unreadable[$table] = $this->short($e);
                if (! $this->isTransient($e)) {
                    $corruption[] = $table;
                }
                Log::warning('[edge-selfheal] table unreadable', ['table' => $table, 'error' => $unreadable[$table]]);
                // The failed read may have taken the link down with it (killed / crashed / interrupted): check before the
                // next table, so a healthy table is never recorded unreadable just because it came after a broken one.
                if ($this->lostConnection($e) || ! $this->alive($conn)) {
                    $consistent = false;
                    $conn = $this->reopen($conn);
                    if ($conn === null) {
                        $dbDown = true;
                        continue;
                    }
                    $this->begin($conn);
                }
            }
        }

        if (! $dbDown && $conn !== null) {
            try {
                if ($conn->transactionLevel() > 0) {
                    $conn->commit(); // read-only: commit just ends the snapshot
                }
            } catch (Throwable) {
            }
        }

        return ['tables' => $tables, 'counts' => $counts, 'unreadable' => $unreadable, 'corruption' => array_values(array_unique($corruption)), 'missing' => $missing, 'consistent' => $consistent && ! $dbDown, 'db_down' => $dbDown];
    }

    /**
     * Read one table (rows as arrays, ordered by id when it has one). Test seam: a subclass can make one table fail or
     * kill the connection to prove the reader carries on.
     *
     * @return list<array<string,mixed>>
     */
    protected function readRows(Connection $conn, string $table, ?Closure $filter): array
    {
        $query = $conn->table($table);
        if ($filter !== null) {
            $filter($query);
        }
        if ($conn->getSchemaBuilder()->hasColumn($table, 'id')) {
            $query->orderBy('id');
        }

        return $query->get()->map(fn ($r) => (array) $r)->all();
    }

    public function isTransient(Throwable $e): bool
    {
        if ($this->lostConnection($e)) {
            return false;
        }
        $errno = $e instanceof QueryException ? (int) ($e->errorInfo[1] ?? 0) : 0;

        return in_array($errno, self::TRANSIENT_ERRNOS, true);
    }

    public function lostConnection(Throwable $e): bool
    {
        return $this->causedByLostConnection($e)
            || str_contains($e->getMessage(), 'server has gone away')
            || str_contains($e->getMessage(), 'Lost connection');
    }

    private function alive(Connection $conn): bool
    {
        try {
            $conn->select('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function open(): ?Connection
    {
        for ($i = 0; $i < max(1, $this->reconnectTries); $i++) {
            try {
                $conn = DB::connection($this->connection);
                $conn->getPdo();

                return $conn;
            } catch (Throwable) {
                DB::purge($this->connection);
                if ($i + 1 < $this->reconnectTries) {
                    usleep($this->reconnectSleepMs * 1000);
                }
            }
        }

        return null;
    }

    private function reopen(Connection $dead): ?Connection
    {
        // Clear Laravel's transaction bookkeeping for the dead connection (its rollBack fails on the lost link but resets
        // the counter + the transactions manager), then drop the instance so the next resolve opens a new link.
        try {
            while ($dead->transactionLevel() > 0) {
                $dead->rollBack();
            }
        } catch (Throwable) {
        }
        DB::purge($this->connection);

        return $this->open();
    }

    private function begin(Connection $conn): void
    {
        try {
            $conn->beginTransaction();
        } catch (Throwable) {
            // A connection that cannot even start a transaction still gets per-table reads attempted.
        }
    }

    private function short(Throwable $e): string
    {
        $errno = $e instanceof QueryException ? (int) ($e->errorInfo[1] ?? 0) : 0;
        $msg = preg_replace('/\s*\(Connection: .*$/s', '', $e->getMessage()) ?? $e->getMessage();

        return mb_substr(($errno ? "[{$errno}] " : '') . $msg, 0, 300);
    }
}
