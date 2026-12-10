<?php

namespace App\Services\Edge\SelfHeal;

use App\Services\Edge\EdgeAuthorityStateFile;
use App\Support\EdgeApplianceLayout;
use Throwable;

/**
 * EDGE 0.9.1 SELF-HEAL — everything the self-heal works with, resolved ONCE from the configuration (fromConfig) or handed in by a
 * test / the real-mysqld rehearsal (every collaborator is a seam: MySQL control, writer tasks, child steps, integrity probe, K9).
 */
class EdgeSelfHealContext
{
    public function __construct(
        public readonly EdgeSelfHealState $state,
        public readonly EdgeSelfHealDb $db,
        public readonly ?EdgeMySqlInstance $instance,
        public readonly EdgeMySqlControl $mysql,
        public readonly EdgeWriterTaskControl $writers,
        public readonly EdgeSelfHealStepRunner $runner,
        public readonly EdgeSelfHealIntegrityProbe $probe,
        public readonly EdgeOwnDataRecoveryContract $ownData,
        public readonly EdgeKeptSnapshotStore $snapshots,
        public readonly EdgeMySqlErrorLogScanner $logs,
        public readonly string $secretsFile,
        public readonly string $workDir,
        public readonly ?string $instanceProblem = null,
    ) {
    }

    public static function fromConfig(): self
    {
        $db = new EdgeSelfHealDb();
        $instance = null;
        $problem = null;
        try {
            $instance = EdgeMySqlInstance::fromIni(self::iniPath(), self::serviceName());
        } catch (Throwable $e) {
            $problem = $e->getMessage();
        }
        $runner = new EdgeSelfHealStepRunner();

        return new self(
            new EdgeSelfHealState(new EdgeAuthorityStateFile()),
            $db,
            $instance,
            self::mysqlControl($instance, $db, $problem),
            EdgeWriterTaskControl::fromConfig(),
            $runner,
            new EdgeSelfHealIntegrityProbe($runner),
            self::ownDataRecovery(),
            app(EdgeKeptSnapshotStore::class),
            new EdgeMySqlErrorLogScanner(),
            self::secretsFilePath(),
            self::workDirPath(),
            $problem,
        );
    }

    public static function iniPath(): string
    {
        return (string) config('edge.self_heal.mysql_ini', 'C:\\BingooEdge\\mysql\\my.ini');
    }

    public static function serviceName(): string
    {
        return (string) config('edge.self_heal.mysql_service', 'BingooEdgeMySQL');
    }

    /**
     * K9: a container binding of the contract (integration), else stream S4's EdgeOwnDataRecovery when it is present and implements
     * the contract, else the fallback that proves nothing.
     */
    public static function ownDataRecovery(): EdgeOwnDataRecoveryContract
    {
        if (app()->bound(EdgeOwnDataRecoveryContract::class)) {
            return app(EdgeOwnDataRecoveryContract::class);
        }
        $s4 = 'App\\Services\\Edge\\SelfHeal\\EdgeOwnDataRecovery';
        if (class_exists($s4) && is_subclass_of($s4, EdgeOwnDataRecoveryContract::class)) {
            return app($s4);
        }

        return new EdgeOwnDataRecoveryUnavailable();
    }

    /** <data_root>/config/selfheal.env: the MySQL root password a rebuild created (SYSTEM + Administrators only). */
    public static function secretsFilePath(): string
    {
        $configured = (string) (config('edge.self_heal.secrets_file') ?? '');
        if ($configured !== '') {
            return $configured;
        }
        $root = EdgeApplianceLayout::dataRoot();

        return $root !== null ? $root . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'selfheal.env'
            : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-selfheal' . DIRECTORY_SEPARATOR . 'selfheal.env');
    }

    /** <data_root>/heal: one-time init files (deleted at once) and the own-data captures (K9). */
    public static function workDirPath(): string
    {
        $configured = (string) (config('edge.self_heal.work_dir') ?? '');
        if ($configured !== '') {
            return rtrim($configured, "/\\");
        }
        $root = EdgeApplianceLayout::dataRoot();

        return $root !== null ? $root . DIRECTORY_SEPARATOR . 'heal' : storage_path('app' . DIRECTORY_SEPARATOR . 'edge-selfheal');
    }

    /**
     * auto on an installed appliance: 'helper' when this process is NOT elevated (the 2-minute task runs as LOCAL SERVICE; every
     * privileged step is a request to the SYSTEM helper), 'service' (direct sc.exe + mysqld --initialize) when it IS elevated - the
     * attended setup's --force-check / --ensure-durability, run from the verified package by an administrator.
     */
    public static function controlMode(?EdgeMySqlInstance $instance): string
    {
        $mode = (string) config('edge.self_heal.mysql_control', 'auto');
        if ($mode !== 'auto') {
            return $mode;
        }
        if ($instance === null || DIRECTORY_SEPARATOR !== '\\' || EdgeApplianceLayout::dataRoot() === null) {
            return 'none';
        }

        return EdgeSystemTools::isElevated() ? 'service' : 'helper';
    }

    private static function mysqlControl(?EdgeMySqlInstance $instance, EdgeSelfHealDb $db, ?string $problem): EdgeMySqlControl
    {
        $mode = self::controlMode($instance);
        if ($mode === 'helper') {
            return new EdgeHelperMySqlControl(EdgeSelfHealHelperClient::fromConfig(), $db->port());
        }
        if ($mode === 'service' && $instance !== null) {
            try {
                return new EdgeWindowsServiceMySqlControl($instance->serviceName, $db->port());
            } catch (Throwable $e) {
                return new EdgeNoMySqlControl($db->port(), $e->getMessage());
            }
        }
        if ($mode === 'process' && $instance !== null) {
            return new EdgeProcessMySqlControl($instance);
        }

        return new EdgeNoMySqlControl($db->port(), $problem ?? 'no MySQL control on this machine (developer tree)');
    }
}
