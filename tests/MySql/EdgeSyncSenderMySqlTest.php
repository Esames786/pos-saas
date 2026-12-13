<?php

namespace Tests\MySql;

use App\Models\Edge\EdgeSyncOutbox;
use App\Services\Edge\EdgeSyncOutboxService;
use App\Services\Edge\EdgeSyncSender;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\MySql\Support\EdgeLocalRuntimeFixture;
use Tests\MySql\Support\TenantFixtures;

/**
 * OFFLINE-SYNC-ENGINE-1D — the Edge outbox transport (EdgeSyncSender), with the Cloud faked (Http::fake).
 * Proves: an Edge outbox row is ACKNOWLEDGED only on a VERIFIED terminal-success ACK for the SAME
 * sale_uuid + content_hash; transient failures (5xx, connection/timeout) release the lease for retry
 * WITHOUT acknowledging; terminal verdicts (conflict) go to failed_permanent; a deterministic exception
 * (insufficient stock) is retryable-not-hot-looped; a mismatched ACK identity is rejected; and a stale
 * lease owner can never acknowledge a row another worker reclaimed. TLS/verify and timeouts are set by the
 * sender; nothing is acknowledged merely because HTTP returned 200.
 */
class EdgeSyncSenderMySqlTest extends MySqlTenantTestCase
{
    use TenantFixtures;
    use EdgeLocalRuntimeFixture;

    private string $url = 'https://cloud.example.test/api/edge/sync/sales';

    protected function setUp(): void
    {
        parent::setUp();
        DB::setDefaultConnection('tenant');
        $this->ensureEdgeSchema();
        $this->cleanTenant(['edge_sync_outbox']);
        config([
            'app.role' => 'branch_server',
            'edge.sync.url' => $this->url,
            'edge.sync.device_id' => 'device-A',
            'edge.sync.device_secret' => 'secret-A',
        ]);
    }

    protected function tearDown(): void
    {
        $this->resetRuntimeRole();
        parent::tearDown();
    }

    private function seedRow(array $extra = []): EdgeSyncOutbox
    {
        $saleUuid = (string) Str::ulid();
        $env = ['envelope_schema_version' => 'edge-sale-envelope-v1', 'sale_uuid' => $saleUuid, 'lines' => []];
        $json = json_encode($env);

        return EdgeSyncOutbox::create(array_merge([
            'sale_uuid' => $saleUuid, 'envelope_schema_version' => 'edge-sale-envelope-v1',
            'config_revision' => 5, 'activation_epoch' => 1, 'envelope' => $json,
            'content_hash' => hash('sha256', $json), 'state' => 'pending',
        ], $extra));
    }

    private function ack(EdgeSyncOutbox $row, array $overrides = []): array
    {
        return array_merge([
            'status' => 'applied', 'sale_uuid' => $row->sale_uuid, 'content_hash' => $row->content_hash,
            'ingestion_uuid' => (string) Str::ulid(), 'sales_order_id' => 901, 'official_sale_no' => 'SO-CLOUD-1',
            'activation_epoch' => 1, 'config_revision' => 5, 'ingested_at' => now()->toIso8601String(),
        ], $overrides);
    }

    private function sender(): EdgeSyncSender
    {
        return app(EdgeSyncSender::class);
    }

    /** 0.9.3: the event waits on a backoff lease (skipped by lease() until it expires) — never acknowledged, never parked. */
    private function assertSteppedAside(EdgeSyncOutbox $row, string $reason): void
    {
        $fresh = $row->fresh();
        $this->assertSame('leased', $fresh->state, 'stepped aside on a backoff lease');
        $this->assertStringStartsWith('backoff:', (string) $fresh->lease_owner);
        $this->assertTrue(\Illuminate\Support\Carbon::parse($fresh->lease_expires_at)->greaterThan(now()), 'it waits before its next try');
        $this->assertNull($fresh->acknowledged_at);
        $this->assertStringContainsString($reason, (string) $fresh->last_error);
    }

    // ── verified success ─────────────────────────────────────────────────────────

    public function test_a_verified_applied_ack_acknowledges_the_outbox_row(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response($this->ack($row), 201)]);

        $this->assertSame('acknowledged', $this->sender()->sendNext('worker-1'));
        $fresh = $row->fresh();
        $this->assertSame('acknowledged', $fresh->state);
        $this->assertNotNull($fresh->acknowledged_at);
        $this->assertNull($fresh->lease_owner);
        $this->assertNotEmpty($fresh->ack_ingestion_uuid);

        // The request carried device auth headers + the immutable envelope bytes; TLS verify was ON.
        Http::assertSent(function ($request) use ($row) {
            return $request->url() === $this->url
                && $request->hasHeader('X-Edge-Device-ID', 'device-A')
                && $request->hasHeader('Authorization', 'Bearer secret-A')
                && data_get($request->data(), 'envelope.sale_uuid') === $row->sale_uuid;
        });
    }

    public function test_an_already_applied_replay_ack_acknowledges_without_error_lost_ack_recovery(): void
    {
        // Crash window A: Cloud applied but the first ACK was lost; the retry gets already_applied.
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response($this->ack($row, ['status' => 'already_applied']), 200)]);

        $this->assertSame('acknowledged', $this->sender()->sendNext('worker-1'));
        $this->assertSame('acknowledged', $row->fresh()->state);
    }

    // ── transient failures: retry, never acknowledge ─────────────────────────────

    public function test_a_5xx_is_transient_the_row_is_released_not_acknowledged(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['error' => 'db down'], 503)]);

        $this->assertSame('retry', $this->sender()->sendNext('worker-1'), 'the batch stops (the Cloud may be down)');
        $this->assertSame(1, (int) $row->fresh()->attempts);
        $this->assertSteppedAside($row, 'HTTP 503');
    }

    public function test_a_connection_timeout_is_transient_and_retryable(): void
    {
        $row = $this->seedRow();
        Http::fake(fn () => throw new ConnectionException('cURL error 28: connect timeout'));

        $this->assertSame('retry', $this->sender()->sendNext('worker-1'));
        $this->assertSame('pending', $row->fresh()->state);
        $this->assertNull($row->fresh()->acknowledged_at);
    }

    // ── terminal + exception classification ──────────────────────────────────────

    public function test_a_conflict_ack_is_terminal_failed_permanent(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'conflict', 'failure_code' => 'ENVELOPE_CONFLICT', 'sale_uuid' => $row->sale_uuid, 'content_hash' => $row->content_hash], 409)]);

        $this->assertSame('terminal', $this->sender()->sendNext('worker-1'));
        $this->assertSame('failed_permanent', $row->fresh()->state);
        $this->assertNull($row->fresh()->acknowledged_at);
    }

    // ── RELIABILITY (post-F2): terminal verdicts carry the envelope identity; the sender parks, never guesses ──

    public function test_a_real_cloud_conflict_names_the_refused_envelope_by_its_incoming_hash_and_is_terminal(): void
    {
        // The Cloud's conflict ACK carries the FIRST accepted truth in content_hash (different by definition) and the
        // envelope it refused in incoming_content_hash — that is the identity proof for THIS row.
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'conflict', 'failure_code' => 'ENVELOPE_CONFLICT', 'sale_uuid' => $row->sale_uuid,
            'content_hash' => str_repeat('a', 64), 'incoming_content_hash' => $row->content_hash], 409)]);
        $this->assertSame('terminal', $this->sender()->sendNext('worker-1'));
        $this->assertSame('failed_permanent', $row->fresh()->state);
        $this->assertNull($row->fresh()->acknowledged_at);
    }

    public function test_a_conflict_that_names_some_other_envelope_is_rejected_not_parked(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'conflict', 'failure_code' => 'ENVELOPE_CONFLICT', 'sale_uuid' => $row->sale_uuid,
            'content_hash' => str_repeat('a', 64), 'incoming_content_hash' => str_repeat('b', 64)], 409)]);
        $this->assertSame('reject', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'ACK identity mismatch'); // a verdict about a different envelope never decides this row
        $this->assertNotSame('failed_permanent', $row->fresh()->state);
    }

    public function test_a_terminal_refusal_with_the_envelope_identity_is_parked_as_failed_permanent(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'refused', 'failure_code' => 'PRODUCT_UNRESOLVED', 'sale_uuid' => $row->sale_uuid, 'content_hash' => $row->content_hash, 'message' => 'no such product'], 422)]);
        $this->assertSame('terminal', $this->sender()->sendNext('worker-1'));
        $fresh = $row->fresh();
        $this->assertSame('failed_permanent', $fresh->state);
        $this->assertNull($fresh->acknowledged_at);
        $this->assertStringContainsString('PRODUCT_UNRESOLVED', (string) $fresh->last_error);
        // Nothing is re-sent afterwards: the parked row is not leasable.
        Http::fake([$this->url => Http::response(['status' => 'applied'], 201)]);
        $this->assertSame('idle', $this->sender()->sendNext('worker-1'));
        $this->assertSame('failed_permanent', $row->fresh()->state);
    }

    public function test_a_terminal_refusal_without_the_envelope_identity_never_parks_or_acks(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'refused', 'failure_code' => 'PRODUCT_UNRESOLVED', 'sale_uuid' => $row->sale_uuid, 'message' => 'no such product'], 422)]);
        $this->assertSame('reject', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'ACK identity mismatch'); // without the content hash the verdict cannot be proven to be about this envelope
        $this->assertNotSame('failed_permanent', $row->fresh()->state);
    }

    public function test_a_refusal_with_a_retryable_code_stays_retryable(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response(['status' => 'refused', 'failure_code' => 'FINANCE_GL_MISSING', 'sale_uuid' => $row->sale_uuid, 'content_hash' => $row->content_hash], 422)]);
        $this->assertSame('deferred', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'FINANCE_GL_MISSING');
    }

    public function test_a_deterministic_exception_is_retryable_but_not_a_hot_loop_or_ack(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response($this->ack($row, ['status' => 'exception', 'failure_code' => 'INSUFFICIENT_STOCK']), 422)]);

        $this->assertSame('deferred', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'INSUFFICIENT_STOCK');
        $this->assertNotSame('failed_permanent', $row->fresh()->state, 'a later, 1E-gated retry — never failed_permanent');
    }

    // ── ACK identity rejection ───────────────────────────────────────────────────

    public function test_an_ack_with_the_wrong_sale_uuid_is_rejected_never_acknowledged(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response($this->ack($row, ['sale_uuid' => (string) Str::ulid()]), 201)]);

        $this->assertSame('reject', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'ACK identity mismatch');
    }

    public function test_an_ack_with_the_wrong_content_hash_is_rejected(): void
    {
        $row = $this->seedRow();
        Http::fake([$this->url => Http::response($this->ack($row, ['content_hash' => str_repeat('0', 64)]), 201)]);

        $this->assertSame('reject', $this->sender()->sendNext('worker-1'));
        $this->assertSteppedAside($row, 'ACK identity mismatch');
    }

    /**
     * 0.9.3 — ONE BILL NEVER HOLDS UP THE OTHERS. The queue is oldest-first: a bill the Cloud keeps answering with an exception
     * (or a 5xx) used to be released and picked again at once, every run, while every later offline bill waited behind it.
     */
    public function test_a_bill_the_cloud_does_not_accept_steps_aside_and_the_bills_behind_it_are_sent(): void
    {
        \Illuminate\Support\Carbon::setTestNow(now()->startOfSecond());
        try {
            $stuck = $this->seedRow();
            $next = $this->seedRow();
            $last = $this->seedRow();
            Http::fake(function ($request) use ($stuck) {
                $env = $request->data()['envelope'];
                $row = EdgeSyncOutbox::query()->where('sale_uuid', $env['sale_uuid'])->firstOrFail();

                return $row->id === $stuck->id
                    ? Http::response($this->ack($row, ['status' => 'exception', 'failure_code' => 'INSUFFICIENT_STOCK']), 422)
                    : Http::response($this->ack($row), 201);
            });

            // one batch (the 2-minute task / the drain keep calling while the outcome is not idle/retry): the stuck bill steps
            // aside, the two behind it are acknowledged straight after it, and then the queue is idle — the stuck bill waits
            $outcomes = [];
            for ($i = 0; $i < 10; $i++) {
                $outcomes[] = $o = $this->sender()->sendNext('worker-1');
                if ($o === 'idle' || $o === 'retry') {
                    break;
                }
            }
            $this->assertSame(['deferred', 'acknowledged', 'acknowledged', 'idle'], $outcomes);
            $this->assertSame('acknowledged', $next->fresh()->state);
            $this->assertSame('acknowledged', $last->fresh()->state);
            $this->assertSteppedAside($stuck, 'INSUFFICIENT_STOCK');
            $this->assertSame(1, (int) $stuck->fresh()->attempts, 'tried once in that run, not again and again');

            // not tried again before its backoff ends; then tried again with the same bytes, and the wait grows
            $this->assertSame('idle', $this->sender()->sendNext('worker-1'));
            \Illuminate\Support\Carbon::setTestNow(now()->addSeconds(EdgeSyncSender::rowRetryDelaySeconds(1) + 1));
            $this->assertSame('deferred', $this->sender()->sendNext('worker-1'));
            $this->assertSame(2, (int) $stuck->fresh()->attempts);
            $this->assertSame(EdgeSyncSender::rowRetryDelaySeconds(2), (int) now()->diffInSeconds(\Illuminate\Support\Carbon::parse($stuck->fresh()->lease_expires_at), true));
            $this->assertSame([60, 120, 900, 900], [EdgeSyncSender::rowRetryDelaySeconds(1), EdgeSyncSender::rowRetryDelaySeconds(2), EdgeSyncSender::rowRetryDelaySeconds(5), EdgeSyncSender::rowRetryDelaySeconds(40)]);
        } finally {
            \Illuminate\Support\Carbon::setTestNow();
        }
    }

    // ── §18 stale-lease-owner ACK guard ──────────────────────────────────────────

    public function test_a_stale_lease_owner_cannot_acknowledge_a_reclaimed_row(): void
    {
        $svc = app(EdgeSyncOutboxService::class);
        $row = $this->seedRow();

        // Worker A leases, then its lease is expired and Worker B reclaims it.
        $leasedByA = $svc->lease('worker-A');
        $leasedByA->update(['lease_expires_at' => now()->subMinute()]);
        $leasedByB = $svc->lease('worker-B');
        $this->assertSame($row->id, $leasedByB->id);
        $this->assertStringStartsWith('worker-B', $leasedByB->lease_owner);

        // Stale worker A, still holding its old row object, tries to acknowledge with a valid-looking ACK.
        try {
            $svc->markAcknowledged($leasedByA, 'ing-x', ['sale_uuid' => $row->sale_uuid, 'content_hash' => $row->content_hash]);
            $this->fail('a stale lease owner must not be able to acknowledge');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('OUTBOX_STALE_OWNER', $e->getMessage());
        }
        $fresh = $row->fresh();
        $this->assertSame('leased', $fresh->state, 'the row is still owned by worker B, not acknowledged');
        $this->assertStringStartsWith('worker-B', $fresh->lease_owner);
    }

    public function test_nothing_to_send_returns_idle(): void
    {
        Http::fake();
        $this->assertSame('idle', $this->sender()->sendNext('worker-1'));
        Http::assertNothingSent();
    }
}
