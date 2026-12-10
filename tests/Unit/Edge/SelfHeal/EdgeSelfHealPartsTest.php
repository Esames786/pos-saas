<?php

namespace Tests\Unit\Edge\SelfHeal;

use App\Services\Edge\SelfHeal\EdgeMySqlErrorLogScanner;
use App\Services\Edge\SelfHeal\EdgeMySqlIni;
use App\Services\Edge\SelfHeal\EdgeMySqlInstance;
use App\Services\Edge\SelfHeal\EdgeSelfHealIntegrityProbe;
use App\Services\Edge\SelfHeal\EdgeSelfHealStepRunner;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * EDGE 0.9.1 SELF-HEAL — the pure parts: the my.ini durability editor (W6), the mysqld error-log scanner (detection), the
 * instance guards (never the shared developer MySQL), the integrity verdict and the child-output JSON reader.
 */
class EdgeSelfHealPartsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e10s3-parts-' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->dir);
        parent::tearDown();
    }

    /** The exact my.ini the 0.9.0 wizard writes (Install-WizMySql). */
    private function wizardIni(): string
    {
        return implode("\r\n", [
            '[mysqld]', 'basedir=C:/BingooEdge/mysql', 'datadir=C:/BingooEdge/mysql-data', 'port=3306', 'bind-address=127.0.0.1', 'mysqlx=OFF',
            'skip-log-bin', 'skip-name-resolve', 'default_authentication_plugin=mysql_native_password', 'character-set-server=utf8mb4',
            'collation-server=utf8mb4_unicode_ci', 'max_allowed_packet=256M', 'innodb_buffer_pool_size=256M', 'log-error=C:/BingooEdge/mysql-error.log',
            '[client]', 'port=3306',
        ]) . "\r\n";
    }

    public function test_durability_lines_are_added_inside_mysqld_without_touching_sizes_order_or_line_endings(): void
    {
        $ini = $this->wizardIni();
        $before = EdgeMySqlIni::analyse($ini);
        $this->assertFalse($before['ok']);
        $this->assertSame('off', $before['binlog']);
        $this->assertSame(['innodb_flush_log_at_trx_commit', 'innodb_doublewrite', 'innodb_flush_method'], array_keys(array_filter($before['lines'], fn ($l) => ! $l['ok'])));

        $r = EdgeMySqlIni::applyDurability($ini);
        $this->assertTrue($r['changed']);
        $this->assertNull($r['error']);
        $this->assertTrue($r['analysis']['ok']);
        $out = $r['content'];
        $this->assertStringNotContainsString("\n", str_replace("\r\n", '', $out), 'CRLF kept, no bare LF');
        foreach (['max_allowed_packet=256M', 'innodb_buffer_pool_size=256M', 'skip-log-bin', 'log-error=C:/BingooEdge/mysql-error.log'] as $kept) {
            $this->assertStringContainsString($kept, $out, 'sizes and existing lines are kept');
        }
        // inserted at the end of [mysqld], before [client]
        $client = strpos($out, '[client]');
        foreach (['innodb_flush_log_at_trx_commit=1', 'innodb_doublewrite=ON', 'innodb_flush_method=unbuffered', EdgeMySqlIni::MARKER] as $line) {
            $this->assertNotFalse(strpos($out, $line));
            $this->assertLessThan($client, strpos($out, $line), "$line sits inside [mysqld]");
        }
        $this->assertSame('3306', EdgeMySqlIni::options($out)['port'], '[client] port untouched');
        // idempotent
        $again = EdgeMySqlIni::applyDurability($out);
        $this->assertFalse($again['changed']);
        $this->assertSame($out, $again['content']);
    }

    public function test_a_wrong_value_is_replaced_in_place_and_a_binlog_gets_sync_binlog(): void
    {
        $ini = "[mysqld]\ndatadir=D:/x\ninnodb_flush_log_at_trx_commit = 2\nloose-innodb-doublewrite=OFF\nlog-bin=edge-bin\nmax_allowed_packet=512M\n";
        $r = EdgeMySqlIni::applyDurability($ini, false);
        $this->assertTrue($r['changed']);
        $lines = explode("\n", $r['content']);
        $this->assertSame('innodb_flush_log_at_trx_commit=1', $lines[2], 'replaced in place');
        $this->assertSame('innodb_doublewrite=ON', $lines[3]);
        $this->assertContains('sync_binlog=1', $lines, 'a binary log is on: every commit syncs it');
        $this->assertContains('max_allowed_packet=512M', $lines);
        $this->assertNotContains('innodb_flush_method=unbuffered', $lines, 'non-Windows: no flush method line');
        $this->assertSame('explicit', $r['analysis']['binlog']);
        // detect_and_recover counts as ON
        $this->assertTrue(EdgeMySqlIni::analyse("[mysqld]\ninnodb_doublewrite=DETECT_AND_RECOVER\ninnodb_flush_log_at_trx_commit=1\nskip-log-bin\n", false)['ok']);
    }

    public function test_a_file_without_a_mysqld_section_is_never_edited(): void
    {
        $r = EdgeMySqlIni::applyDurability("[client]\nport=3306\n");
        $this->assertFalse($r['changed']);
        $this->assertStringStartsWith('NO_MYSQLD_SECTION', (string) $r['error']);
    }

    public function test_scanner_finds_the_10_december_markers_once_and_ignores_warnings(): void
    {
        $log = $this->dir . DIRECTORY_SEPARATOR . 'mysql-error.log';
        $now = time();
        $ts = gmdate('Y-m-d\TH:i:s', $now - 60) . '.123456Z';
        file_put_contents($log, implode("\n", [
            "$ts 0 [System] [MY-010116] [Server] mysqld (mysqld 8.0.30) starting as process 4242",
            "$ts 0 [Warning] [MY-010068] [Server] CA certificate ca.pem is self signed.",
            "$ts 7 [ERROR] [MY-011971] [InnoDB] Page [page id: space=12, page number=7] log sequence number 991223344 is in the future! Current system log sequence number 8812.",
            "$ts 7 [ERROR] [MY-013183] [InnoDB] Assertion failure: fil0fil.cc:7417:err == DB_SUCCESS thread 1234",
            'InnoDB: We intentionally generate a memory trap.',
            "$ts 0 [Warning] [MY-012111] [InnoDB] Tablespace 23 was not found at ./other/x.ibd (a warning, not an error)",
        ]) . "\n");
        $s = new EdgeMySqlErrorLogScanner();
        $r = $s->scan($log, null, $now);
        $this->assertTrue($r['readable']);
        $this->assertTrue($r['crash']);
        $this->assertCount(2, $r['findings'], 'the two [ERROR] markers; warnings never count');
        $this->assertStringContainsString('MY-011971', $r['findings'][0]['line']);

        // nothing new since the cursor -> nothing found
        $this->assertSame([], $s->scan($log, $r['cursor'], $now)['findings']);
        // a new table marker after the cursor
        file_put_contents($log, "$ts 9 [ERROR] [MY-012592] [InnoDB] Operating system error number 2. Tablespace bingoo_edge_local/sales_orders is missing\n", FILE_APPEND);
        $r2 = $s->scan($log, $r['cursor'], $now);
        $this->assertFalse($r2['crash']);
        $this->assertTrue($r2['table']);
        // the log shrank (new data folder, rotated): read from the start
        file_put_contents($log, "$ts 0 [System] [MY-010931] [Server] ready for connections.\n");
        $r3 = $s->scan($log, $r2['cursor'], $now);
        $this->assertSame([], $r3['findings']);
        $this->assertSame(filesize($log), $r3['cursor']['offset']);
        $this->assertSame(['offset' => filesize($log), 'size' => filesize($log)], $s->endCursor($log));
        $this->assertFalse($s->scan($this->dir . '/missing.log', null)['readable']);
    }

    public function test_a_first_scan_ignores_markers_older_than_a_day(): void
    {
        $log = $this->dir . DIRECTORY_SEPARATOR . 'old.log';
        $now = time();
        $old = gmdate('Y-m-d\TH:i:s', $now - 3 * 86400) . '.000000Z';
        $recent = gmdate('Y-m-d\TH:i:s', $now - 600) . '.000000Z';
        file_put_contents($log, "$old 7 [ERROR] [MY-011971] [InnoDB] log sequence number 5 is in the future!\nInnoDB: continuation of the old crash\n");
        $this->assertSame([], (new EdgeMySqlErrorLogScanner())->scan($log, null, $now)['findings'], 'a crash repaired by hand weeks ago does not rebuild a healthy box');
        file_put_contents($log, "$recent 7 [ERROR] [MY-011971] [InnoDB] log sequence number 6 is in the future!\n", FILE_APPEND);
        $this->assertCount(1, (new EdgeMySqlErrorLogScanner())->scan($log, null, $now)['findings']);
        // with a cursor (not a first scan) age does not matter
        $this->assertCount(2, (new EdgeMySqlErrorLogScanner())->scan($log, ['offset' => 0, 'size' => 0], $now)['findings']);
    }

    public function test_instance_reads_the_option_file_and_refuses_anything_but_its_own_mysql(): void
    {
        $base = $this->dir . DIRECTORY_SEPARATOR . 'mysql';
        mkdir($base . DIRECTORY_SEPARATOR . 'bin', 0777, true);
        touch($base . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'mysqld.exe' : 'mysqld'));
        $data = $this->dir . DIRECTORY_SEPARATOR . 'mysql-data';
        mkdir($data);
        $ini = $base . DIRECTORY_SEPARATOR . 'my.ini';
        file_put_contents($ini, "[mysqld]\nbasedir=$base\ndatadir=$data\nport=3317\nlog-error=edge.err\n");
        $i = EdgeMySqlInstance::fromIni($ini, 'BingooEdgeMySQL');
        $this->assertSame(3317, $i->port);
        $this->assertSame(EdgeMySqlInstance::norm($data . '/edge.err'), $i->errorLogPath(), 'a relative log-error lives in the datadir');
        $i->assertRepairable(3317);

        $at = new \DateTimeImmutable('2026-12-10 16:53:00');
        $p1 = $i->newBrokenPath($at);
        $this->assertStringEndsWith('mysql-data-broken-20261210165300', $p1);
        mkdir($p1);
        $this->assertStringEndsWith('-2', $i->newBrokenPath($at), 'never reuses a name');
        mkdir($data . '-broken-20261201000000');
        $this->assertSame([EdgeMySqlInstance::norm($p1), EdgeMySqlInstance::norm($data . '-broken-20261201000000')], $i->brokenFolders(), 'newest first');

        $refuse = function (callable $fn, string $needle) {
            try {
                $fn();
                $this->fail('expected a refusal: ' . $needle);
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($needle, $e->getMessage());
            }
        };
        $refuse(fn () => $i->assertRepairable(3306), 'not the Edge DB port');
        $laragon = new EdgeMySqlInstance($ini, $base, 'D:/laragon2/data/mysql-8', 3317, null, 'BingooEdgeMySQL');
        $refuse(fn () => $laragon->assertRepairable(3317), 'Laragon');
        $root = new EdgeMySqlInstance($ini, $base, 'C:', 3317, null, 'BingooEdgeMySQL');
        $refuse(fn () => $root->assertRepairable(3317), 'root');
        $noBin = new EdgeMySqlInstance($ini, $this->dir . '/nowhere', $data, 3317, null, 'BingooEdgeMySQL');
        $refuse(fn () => $noBin->assertRepairable(3317), 'no mysqld');
        $refuse(fn () => EdgeMySqlInstance::fromIni($this->dir . '/none.ini', 'x'), 'SELF_HEAL_NO_MY_INI');
        file_put_contents($this->dir . '/nodata.ini', "[mysqld]\nport=1\n");
        $refuse(fn () => EdgeMySqlInstance::fromIni($this->dir . '/nodata.ini', 'x'), 'SELF_HEAL_NO_DATADIR');
    }

    public function test_integrity_verdict_and_child_json(): void
    {
        $ok = ['table' => 'a', 'status' => 'ok', 'msg' => 'OK'];
        $this->assertSame(EdgeSelfHealIntegrityProbe::OK, EdgeSelfHealIntegrityProbe::verdict([$ok, ['table' => 'b', 'status' => 'absent', 'msg' => '']]));
        $this->assertSame(EdgeSelfHealIntegrityProbe::CORRUPT, EdgeSelfHealIntegrityProbe::verdict([$ok, ['table' => 'b', 'status' => 'corrupt', 'msg' => 'Corrupt']]));
        $this->assertSame(EdgeSelfHealIntegrityProbe::CRASH, EdgeSelfHealIntegrityProbe::verdict([['table' => 'b', 'status' => 'corrupt', 'msg' => ''], ['table' => 'c', 'status' => 'lost', 'msg' => 'errno 2013']]), 'a server that died during CHECK outranks everything');
        $this->assertSame(EdgeSelfHealIntegrityProbe::MISSING, EdgeSelfHealIntegrityProbe::verdict([['table' => 'edge_local_meta', 'status' => 'missing', 'msg' => '']]));
        $this->assertSame(EdgeSelfHealIntegrityProbe::INCONCLUSIVE, EdgeSelfHealIntegrityProbe::verdict([['table' => 'x', 'status' => 'error', 'msg' => 'errno 1205']]), 'a lock wait is not corruption');

        $this->assertSame(['a' => 1], EdgeSelfHealStepRunner::lastJson("noise\n{\"a\":1}"));
        $this->assertSame(['b' => ['c' => 2]], EdgeSelfHealStepRunner::lastJson("line\n{\n    \"b\": {\n        \"c\": 2\n    }\n}\n"));
        $this->assertNull(EdgeSelfHealStepRunner::lastJson('PHP Fatal error: ...'));
    }
}
