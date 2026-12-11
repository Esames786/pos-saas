<?php

namespace App\Services\Edge\SelfHeal;

use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — the Branch Server's OWN MySQL instance, read from its option file (my.ini written by the setup wizard:
 * basedir C:/BingooEdge/mysql, datadir C:/BingooEdge/mysql-data, service BingooEdgeMySQL).
 *
 * The self-heal stops, moves aside and re-initialises THIS instance's data folder, so every path is checked before anything is
 * touched (assertRepairable): the option file must name a datadir and a basedir with mysqld, the port must be the Edge DB port the
 * app uses, and neither the data folder nor the option file may sit in a shared developer MySQL (a Laragon tree) — the shop PC has
 * none, a developer laptop does.
 */
final class EdgeMySqlInstance
{
    public const BROKEN_SUFFIX = '-broken-';

    public function __construct(
        public readonly string $iniPath,
        public readonly string $basedir,
        public readonly string $datadir,
        public readonly int $port,
        public readonly ?string $errorLog,
        public readonly string $serviceName,
    ) {
    }

    public static function fromIni(string $iniPath, string $serviceName): self
    {
        if (! is_file($iniPath)) {
            throw new RuntimeException('SELF_HEAL_NO_MY_INI: the MySQL option file ' . $iniPath . ' does not exist.');
        }
        $opts = EdgeMySqlIni::options((string) file_get_contents($iniPath));
        $datadir = isset($opts['datadir']) && is_string($opts['datadir']) ? self::norm($opts['datadir']) : '';
        $basedir = isset($opts['basedir']) && is_string($opts['basedir']) ? self::norm($opts['basedir']) : self::norm(dirname($iniPath));
        if ($datadir === '') {
            throw new RuntimeException('SELF_HEAL_NO_DATADIR: ' . $iniPath . ' names no datadir.');
        }
        $log = isset($opts['log_error']) && is_string($opts['log_error']) && $opts['log_error'] !== '' ? self::norm($opts['log_error']) : null;
        if ($log !== null && ! self::isAbsolute($log)) {
            $log = $datadir . DIRECTORY_SEPARATOR . $log;
        }

        return new self(self::norm($iniPath), $basedir, $datadir, (int) ($opts['port'] ?? 3306), $log, $serviceName);
    }

    public function mysqldExe(): string
    {
        return $this->basedir . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'mysqld.exe' : 'mysqld');
    }

    /** The error log mysqld writes: log-error from my.ini, else the newest *.err in the datadir. */
    public function errorLogPath(): ?string
    {
        if ($this->errorLog !== null) {
            return $this->errorLog;
        }
        $files = glob($this->datadir . DIRECTORY_SEPARATOR . '*.err') ?: [];
        usort($files, fn ($a, $b) => (int) @filemtime($b) <=> (int) @filemtime($a));

        return $files[0] ?? null;
    }

    /** mysql-data-broken-<YmdHis>[-n] beside the datadir (a fresh, unused name). */
    public function newBrokenPath(\DateTimeInterface $at): string
    {
        $base = $this->datadir . self::BROKEN_SUFFIX . $at->format('YmdHis');
        $path = $base;
        for ($i = 2; file_exists($path); $i++) {
            $path = $base . '-' . $i;
        }

        return $path;
    }

    /** @return list<string> broken data folders beside the datadir, newest first */
    public function brokenFolders(): array
    {
        $dirs = array_filter(glob($this->datadir . self::BROKEN_SUFFIX . '*', GLOB_ONLYDIR) ?: [], 'is_dir');
        usort($dirs, fn ($a, $b) => strcmp(basename($b), basename($a)));

        return array_values(array_map([self::class, 'norm'], $dirs));
    }

    /**
     * Every path guard the destructive repair relies on. Throws SELF_HEAL_UNSAFE_INSTANCE with the reason.
     */
    public function assertRepairable(int $appDbPort): void
    {
        if ($this->port !== $appDbPort) {
            throw new RuntimeException("SELF_HEAL_UNSAFE_INSTANCE: my.ini port {$this->port} is not the Edge DB port {$appDbPort} - refusing to touch another MySQL.");
        }
        // The DATA and the option file decide what is touched; the basedir only supplies the mysqld binary (read, never written).
        foreach (['datadir' => $this->datadir, 'my.ini' => $this->iniPath] as $what => $p) {
            if (stripos(str_replace('\\', '/', $p), '/laragon') !== false) {
                throw new RuntimeException("SELF_HEAL_UNSAFE_INSTANCE: the {$what} {$p} is inside a Laragon tree (a shared developer MySQL) - refusing.");
            }
        }
        $d = rtrim(str_replace('\\', '/', $this->datadir), '/');
        if ($d === '' || preg_match('#^[A-Za-z]:$#', $d) || substr_count($d, '/') < 1) {
            throw new RuntimeException("SELF_HEAL_UNSAFE_INSTANCE: the datadir {$this->datadir} is a drive or filesystem root - refusing.");
        }
        if (! is_file($this->mysqldExe())) {
            throw new RuntimeException('SELF_HEAL_UNSAFE_INSTANCE: no mysqld at ' . $this->mysqldExe() . '.');
        }
    }

    /** Non-secret description (paths and the port). */
    public function describe(): array
    {
        return ['my_ini' => $this->iniPath, 'basedir' => $this->basedir, 'datadir' => $this->datadir, 'port' => $this->port,
            'error_log' => $this->errorLogPath(), 'service' => $this->serviceName];
    }

    public static function norm(string $p): string
    {
        $p = trim($p, " \t\"'");

        return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $p), DIRECTORY_SEPARATOR);
    }

    private static function isAbsolute(string $p): bool
    {
        return preg_match('#^([A-Za-z]:)?[\\\\/]#', $p) === 1;
    }
}
