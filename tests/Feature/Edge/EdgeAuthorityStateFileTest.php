<?php

namespace Tests\Feature\Edge;

use App\Services\Edge\EdgeAuthorityStateFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * 0.9.1 SELF-HEAL K3 — the authority state file the heartbeat reads when the local DB is down (10 Dec Khatri incident).
 */
class EdgeAuthorityStateFileTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'edge-state-test-' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->dir);
        parent::tearDown();
    }

    public function test_missing_file_reads_as_null_and_update_creates_it_with_defaults(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        $this->assertNull($file->read());
        $this->assertFalse($file->exists());

        $state = $file->merge(['edge_state' => 'standby', 'seq' => 41, 'branch_id' => 1], 'worker');

        $this->assertTrue($file->exists());
        $this->assertSame('standby', $state['edge_state']);
        $this->assertSame(41, $state['seq']);
        $this->assertSame('worker', $state['writer']);
        $this->assertSame(EdgeAuthorityStateFile::VERSION, $state['v']);
        $this->assertFalse($state['detached']);
        $this->assertArrayHasKey('health', $state);
        $this->assertNotNull($state['updated_at']);
        $this->assertSame($state, $file->read());
    }

    public function test_update_is_read_modify_write_and_keeps_unknown_keys(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        $file->merge(['seq' => 5, 'future_key' => 'kept'], 'worker');
        $next = $file->update(fn (array $s) => array_merge($s, ['seq' => $s['seq'] + 1]), 'loop');

        $this->assertSame(6, $next['seq']);
        $this->assertSame('kept', $next['future_key']);
        $this->assertSame('loop', $file->read()['writer']);
    }

    public function test_corrupt_or_foreign_content_reads_as_null_and_is_replaced_by_the_next_write(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        File::ensureDirectoryExists($this->dir);
        file_put_contents($file->path(), '{"half":');
        $this->assertNull($file->read());
        file_put_contents($file->path(), '{"no_version":true}');
        $this->assertNull($file->read());

        $file->merge(['edge_state' => 'local_active'], 'takeover');
        $this->assertSame('local_active', $file->read()['edge_state']);
    }

    public function test_no_temp_files_are_left_behind(): void
    {
        $file = new EdgeAuthorityStateFile($this->dir);
        for ($i = 0; $i < 5; $i++) {
            $file->merge(['seq' => $i], 'loop');
        }
        $left = array_values(array_filter(scandir($this->dir), fn ($f) => str_ends_with($f, '.tmp')));
        $this->assertSame([], $left);
    }

    public function test_directory_falls_back_to_config_then_storage(): void
    {
        config(['edge.state.dir' => $this->dir . DIRECTORY_SEPARATOR . 'cfg']);
        $this->assertSame($this->dir . DIRECTORY_SEPARATOR . 'cfg', (new EdgeAuthorityStateFile)->directory());

        config(['edge.state.dir' => null, 'edge.appliance.data_root' => null]);
        $this->assertStringEndsWith('edge-state', (new EdgeAuthorityStateFile)->directory());
    }
}
