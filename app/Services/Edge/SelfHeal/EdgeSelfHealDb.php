<?php

namespace App\Services\Edge\SelfHeal;

use App\Support\EdgeLocalDatabase;
use PDO;
use PDOException;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — short, bounded PDO connections to the Edge-local database for the self-heal's own checks (never the
 * Laravel connection, which may hold a socket to a mysqld that has died). Credentials come from the app config (appliance.env);
 * nothing here prints them.
 */
class EdgeSelfHealDb
{
    /** MySQL client errors that mean "the server went away under us" — during a CHECK TABLE that is a crash = corruption. */
    public const LOST_CONNECTION = [2006, 2013, 2055];

    public function __construct(private readonly ?array $config = null)
    {
    }

    public function config(): array
    {
        return $this->config ?? (array) config('database.connections.' . EdgeLocalDatabase::CONNECTION, []);
    }

    public function database(): string
    {
        return (string) ($this->config()['database'] ?? '');
    }

    public function port(): int
    {
        return (int) ($this->config()['port'] ?? 3306);
    }

    public function host(): string
    {
        return (string) ($this->config()['host'] ?? '127.0.0.1');
    }

    public function username(): string
    {
        return (string) ($this->config()['username'] ?? '');
    }

    /** @internal the Edge user's password, only for the one-time init file (never logged, never on a command line). */
    public function password(): string
    {
        return (string) ($this->config()['password'] ?? '');
    }

    /** A fresh connection; $withDatabase=false connects to the server only (the DB may not exist). */
    public function connect(bool $withDatabase = true, int $timeout = 3): PDO
    {
        $c = $this->config();
        $dsn = 'mysql:host=' . $this->host() . ';port=' . $this->port() . ';charset=utf8mb4' . ($withDatabase ? ';dbname=' . $this->database() : '');
        $pdo = new PDO($dsn, (string) ($c['username'] ?? ''), (string) ($c['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => $timeout,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);

        return $pdo;
    }

    /**
     * One bounded probe: connect + SELECT 1 + server uptime + whether the Edge schema exists and is bound.
     *
     * @return array{reachable: bool, error_kind: ?string, errno: ?int, uptime: ?int, database_exists: ?bool, schema_present: ?bool, bound: ?bool}
     */
    public function probe(int $timeout = 3): array
    {
        $out = ['reachable' => false, 'error_kind' => null, 'errno' => null, 'uptime' => null, 'database_exists' => null, 'schema_present' => null, 'bound' => null];
        try {
            $pdo = $this->connect(false, $timeout);
            $pdo->query('SELECT 1')->fetchColumn();
            $out['reachable'] = true;
            $row = $pdo->query("SHOW GLOBAL STATUS LIKE 'Uptime'")->fetch();
            $out['uptime'] = isset($row['Value']) ? (int) $row['Value'] : null;
            $st = $pdo->prepare('SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ?');
            $st->execute([$this->database()]);
            $out['database_exists'] = $st->fetchColumn() !== false;
            if ($out['database_exists']) {
                $st = $pdo->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME IN ('edge_local_meta','edge_sync_outbox')");
                $st->execute([$this->database()]);
                $out['schema_present'] = (int) $st->fetchColumn() === 2;
                if ($out['schema_present']) {
                    $pdo->exec('USE `' . str_replace('`', '``', $this->database()) . '`');
                    $out['bound'] = (int) $pdo->query("SELECT COUNT(*) FROM edge_local_meta WHERE singleton_guard = 1 AND runtime_state = 'bootstrapped'")->fetchColumn() > 0;
                }
            }
        } catch (PDOException $e) {
            $errno = self::errno($e);
            $out['errno'] = $errno;
            $out['error_kind'] = self::classify($errno, $e->getMessage());
        } catch (Throwable $e) {
            $out['error_kind'] = 'error';
        }

        return $out;
    }

    /**
     * What the OLD database holds that only this appliance has. Each count is null when that table could not be read.
     *
     * @return array{outbox_unsynced: ?int, credentials: ?int, local_customers: ?int, errors: array<string,string>, lost_connection: bool}
     */
    public function census(int $timeout = 5): array
    {
        $queries = [
            EdgeOwnDataRecoveryContract::COUNT_OUTBOX_UNSYNCED => "SELECT COUNT(*) FROM edge_sync_outbox WHERE state <> 'acknowledged'",
            EdgeOwnDataRecoveryContract::COUNT_CREDENTIALS => 'SELECT COUNT(*) FROM edge_local_user_credentials',
            EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS => "SELECT COUNT(*) FROM customers WHERE edge_origin = 'local'",
        ];
        $out = ['errors' => [], 'lost_connection' => false];
        $pdo = null;
        foreach ($queries as $key => $sql) {
            $out[$key] = null;
            if ($out['lost_connection']) {
                $out['errors'][$key] = 'server went away earlier in the census';
                continue;
            }
            try {
                $pdo ??= $this->connect(true, $timeout);
                $out[$key] = (int) $pdo->query($sql)->fetchColumn();
            } catch (PDOException $e) {
                $errno = self::errno($e);
                if ($errno === 1146 && $key === EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS) {
                    $out[$key] = 0;            // no customers table: nothing local
                    continue;
                }
                if ($errno === 1054 && $key === EdgeOwnDataRecoveryContract::COUNT_LOCAL_CUSTOMERS) {
                    $out[$key] = 0;            // a schema before Phase 4 has no local-origin customers
                    continue;
                }
                $out['errors'][$key] = 'errno ' . $errno;
                if (in_array($errno, self::LOST_CONNECTION, true) || $errno === 2002) {
                    $out['lost_connection'] = true;
                }
            } catch (Throwable $e) {
                $out['errors'][$key] = get_class($e);
            }
        }

        return $out;
    }

    public static function errno(PDOException $e): int
    {
        $info = $e->errorInfo;
        if (is_array($info) && isset($info[1]) && is_numeric($info[1])) {
            return (int) $info[1];
        }
        if (preg_match('/\b(1\d{3}|2\d{3})\b/', $e->getMessage(), $m)) {
            return (int) $m[1];
        }

        return (int) $e->getCode();
    }

    /** refused | access_denied | unknown_database | lost | timeout | error */
    public static function classify(int $errno, string $message = ''): string
    {
        return match (true) {
            $errno === 1045 || $errno === 1044 => 'access_denied',
            $errno === 1049 => 'unknown_database',
            in_array($errno, self::LOST_CONNECTION, true) => 'lost',
            $errno === 2002 || $errno === 2003 || stripos($message, 'refused') !== false => 'refused',
            stripos($message, 'timed out') !== false || stripos($message, 'timeout') !== false => 'timeout',
            default => 'error',
        };
    }
}
