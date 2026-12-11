<?php

namespace App\Services\Edge\SelfHeal;

use PDO;
use PDOException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — CHECK TABLE on the busy Edge tables, in a SEPARATE PROCESS with a deadline.
 *
 * CHECK TABLE reads every page of a table, so on a page with a lost write InnoDB may abort mysqld in the middle of the check (that
 * is exactly what happened on every INSERT into sales_orders on 10 Dec). The check therefore runs in a child
 * (`edge:local:self-heal --integrity-probe --json`): the parent only reads its verdict. "Lost connection during CHECK" means the
 * server died on that table = corrupt (kind crash); a child that runs past the deadline is INCONCLUSIVE (a long lock is not a
 * corruption) and is checked again on the next run.
 */
class EdgeSelfHealIntegrityProbe
{
    public const OK = 'ok';
    public const CORRUPT = 'corrupt';         // CHECK said so (server alive): the Edge schema is damaged
    public const CRASH = 'crash';             // the server died during the check: InnoDB is damaged
    public const MISSING = 'missing';         // a table of a bound schema is gone
    public const INCONCLUSIVE = 'inconclusive';

    /** The tables the appliance writes all day (10 Dec: sales_orders broke) + the own-data tables. */
    public const DEFAULT_TABLES = [
        'edge_local_meta', 'edge_sync_outbox', 'edge_local_user_credentials', 'sales_orders', 'sales_order_lines', 'sale_payments',
        'shifts', 'customers', 'edge_returnable_sales', 'edge_returnable_sale_lines', 'kot_batches', 'kot_batch_lines', 'print_jobs',
        'edge_local_print_deliveries', 'edge_operational_stock_balances', 'edge_operational_stock_movements',
    ];

    public function __construct(private readonly EdgeSelfHealStepRunner $runner)
    {
    }

    /** @return list<string> */
    public static function tables(): array
    {
        $t = config('edge.self_heal.check_tables');

        return is_array($t) && $t !== [] ? array_values(array_map('strval', $t)) : self::DEFAULT_TABLES;
    }

    /**
     * Run the check in a child process.
     *
     * @return array{verdict: string, results: list<array{table: string, status: string, msg: string}>, seconds: float, detail: ?string}
     */
    public function check(int $timeoutSeconds): array
    {
        $t0 = microtime(true);
        [$code, $out, $err] = $this->runner->artisan(['edge:local:self-heal', '--integrity-probe', '--json'], $timeoutSeconds);
        $doc = EdgeSelfHealStepRunner::lastJson($out);
        $seconds = round(microtime(true) - $t0, 2);
        if (! is_array($doc) || ! isset($doc['results'])) {
            $timedOut = $code === 124 || stripos($err, 'timed out') !== false;

            return ['verdict' => $timedOut ? self::INCONCLUSIVE : self::CRASH, 'results' => [], 'seconds' => $seconds,
                'detail' => $timedOut ? 'the integrity probe ran past ' . $timeoutSeconds . ' s' : 'the integrity probe died (exit ' . $code . '): ' . mb_substr(trim($err), 0, 200)];
        }

        return ['verdict' => self::verdict($doc['results']), 'results' => $doc['results'], 'seconds' => $seconds, 'detail' => $doc['detail'] ?? null];
    }

    /** The worst status wins: crash > missing/corrupt > ok. */
    public static function verdict(array $results): string
    {
        $statuses = array_column($results, 'status');
        if (in_array('lost', $statuses, true)) {
            return self::CRASH;
        }
        if (in_array('corrupt', $statuses, true)) {
            return self::CORRUPT;
        }
        if (in_array('missing', $statuses, true)) {
            return self::MISSING;
        }
        if (in_array('error', $statuses, true)) {
            return self::INCONCLUSIVE;
        }

        return self::OK;
    }

    /**
     * IN THE CHILD: CHECK TABLE each table that exists. Stops at the first lost connection (the server is gone).
     *
     * @return list<array{table: string, status: string, msg: string}>
     */
    public static function runChecks(PDO $pdo, array $tables): array
    {
        $out = [];
        try {
            $pdo->exec('SET SESSION lock_wait_timeout = 30');
            $existing = array_flip(array_map('strtolower', $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) ?: []));
        } catch (PDOException $e) {
            $errno = EdgeSelfHealDb::errno($e);

            return [['table' => '*', 'status' => in_array($errno, EdgeSelfHealDb::LOST_CONNECTION, true) ? 'lost' : 'error', 'msg' => 'errno ' . $errno]];
        }
        foreach ($tables as $table) {
            if (! isset($existing[strtolower($table)])) {
                $out[] = ['table' => $table, 'status' => in_array($table, ['edge_local_meta', 'edge_sync_outbox'], true) ? 'missing' : 'absent', 'msg' => 'not in the schema'];
                continue;
            }
            try {
                $rows = $pdo->query('CHECK TABLE `' . str_replace('`', '``', $table) . '`')->fetchAll(PDO::FETCH_ASSOC);
                $status = 'ok';
                $msg = 'OK';
                foreach ($rows as $r) {
                    $type = strtolower((string) ($r['Msg_type'] ?? ''));
                    $text = (string) ($r['Msg_text'] ?? '');
                    if ($type === 'error' || ($type === 'status' && strcasecmp($text, 'OK') !== 0)) {
                        $status = preg_match('/doesn.t exist|is missing|tablespace/i', $text) ? 'missing' : 'corrupt';
                        $msg = mb_substr($text, 0, 200);
                    }
                }
                $out[] = ['table' => $table, 'status' => $status, 'msg' => $msg];
            } catch (PDOException $e) {
                $errno = EdgeSelfHealDb::errno($e);
                $lost = in_array($errno, EdgeSelfHealDb::LOST_CONNECTION, true);
                $out[] = ['table' => $table, 'status' => $lost ? 'lost' : ($errno === 1146 || $errno === 1812 ? 'missing' : 'error'), 'msg' => 'errno ' . $errno];
                if ($lost) {
                    break;
                }
            } catch (Throwable $e) {
                $out[] = ['table' => $table, 'status' => 'error', 'msg' => get_class($e)];
            }
        }

        return $out;
    }
}
