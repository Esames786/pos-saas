<?php

namespace Tests\MySql;

use App\Http\Controllers\Tenant\OfflineEdgeController;
use App\Mail\EdgeBranchServerAlertMail;
use App\Models\Tenant\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Spatie\Permission\PermissionRegistrar;
use Tests\MySql\Support\EdgeSetupCloudFixture;

/**
 * EDGE 0.9.1 (W8) — `edge:alerts:watch`, the Branch Server email alert, through the real command on a real tenant DB:
 *   SILENT only while a shift is open or after a refused sale (the nightly switch-off stays quiet); SICK after 60 s; one email
 *   per episode + one "back to normal"; detached / never-heard branches are not watched; a failed send changes nothing and
 *   is retried; recipients = EDGE_ALERT_EMAILS ∪ the branch's Owner-only "Alert email" field (Settings → Offline Edge).
 */
class EdgeAlertWatchMySqlTest extends MySqlTenantTestCase
{
    use EdgeSetupCloudFixture;

    public const TENANT_CODE = 'e10alert';

    private int $terminalA;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([ValidateCsrfToken::class, VerifyCsrfToken::class]);
        $this->seedEdgeCloud(['tenant.offline-edge.index']);
        $c = DB::connection('tenant');
        $c->table('edge_branch_authority_leases')->delete();
        $c->table('shifts')->delete();
        $this->terminalA = (int) $c->table('terminals')->insertGetId(['branch_id' => $this->branchA, 'code' => 'T-A1', 'name' => 'Counter 1', 'status' => 'active', 'created_at' => now(), 'updated_at' => now()]);
        // 17:16 in the shop (Asia/Karachi, the branch's zone) = 12:16 UTC.
        Carbon::setTestNow(Carbon::create(2026, 12, 10, 12, 16, 0, 'UTC'));
        config(['edge.alerts.emails' => 'ops@bingoo.test', 'edge.alerts.silent_after_seconds' => 120, 'edge.alerts.sick_after_seconds' => 60]);
        Mail::fake();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        try {
            DB::connection('tenant')->table('shifts')->delete();
            $this->cleanupEdgeCloud();
        } catch (\Throwable $e) {
        }
        parent::tearDown();
    }

    private function lease(array $attrs = []): void
    {
        $c = DB::connection('tenant');
        $c->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->delete();
        $c->table('edge_branch_authority_leases')->insert($attrs + [
            'branch_id' => $this->branchA, 'device_public_uuid' => 'device-a', 'holder' => 'cloud', 'edge_state' => 'standby',
            'heartbeat_seq' => 5, 'lease_ttl_seconds' => 120, 'last_heartbeat_at' => now(), 'expires_at' => now()->addSeconds(120),
            'edge_health' => 'ok', 'edge_health_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function updateLease(array $attrs): void
    {
        DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->update($attrs);
    }

    /** A healthy beat right now. */
    private function beatNow(string $health = 'ok'): void
    {
        $this->updateLease(['last_heartbeat_at' => now(), 'expires_at' => now()->addSeconds(120), 'edge_health' => $health, 'edge_health_at' => now(), 'fenced_at' => null]);
    }

    private function openShift(): void
    {
        DB::connection('tenant')->table('shifts')->insert(['branch_id' => $this->branchA, 'terminal_id' => $this->terminalA, 'opened_by_user_id' => $this->users['owner'],
            'opened_at' => now()->subHours(3), 'status' => 'open', 'created_at' => now(), 'updated_at' => now()]);
    }

    private function watch(int $exit = 0): void
    {
        $this->artisan('edge:alerts:watch', ['--tenant' => self::TENANT_CODE])->assertExitCode($exit);
        config(['database.connections.tenant.database' => $this->tenantDb]);
        DB::purge('tenant');
    }

    private function minute(int $n = 1): void
    {
        Carbon::setTestNow(Carbon::now()->addMinutes($n));
    }

    private function alertState(): array
    {
        $r = DB::connection('tenant')->table('edge_branch_authority_leases')->where('branch_id', $this->branchA)->first(['alert_state', 'alert_sent_at', 'alert_episode_started_at']);

        return (array) $r;
    }

    private function asUser(string $user): static
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        return $this->actingAs(User::on('tenant')->find($this->users[$user]), 'tenant');
    }

    public function test_silent_while_a_shift_is_open_sends_once_and_back_to_normal_once(): void
    {
        $this->openShift();
        $this->lease(); // beat at 17:16 shop time
        $this->watch();
        Mail::assertNothingSent();

        $this->minute(3); // 3 minutes of silence with the shop open
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
        Mail::assertSent(EdgeBranchServerAlertMail::class, function (EdgeBranchServerAlertMail $m) {
            $html = $m->render();

            return $m->kind === 'silent' && $m->hasTo('ops@bingoo.test')
                && $m->subjectLine() === 'Bingoo: Alpha Branch Branch Server silent since 5:16 PM'
                && str_ends_with((string) $m->pageUrl, '://' . $this->host . '/settings/offline-edge')
                && str_contains($html, 'switch on the Branch Server PC') && str_contains($html, 'Detach')
                && ! str_contains($html, 'secret');
        });
        $state = $this->alertState();
        $this->assertSame('silent', $state['alert_state']);
        $this->assertNotNull($state['alert_sent_at']);

        // The next minutes: no duplicate.
        $this->minute();
        $this->watch();
        $this->minute();
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);

        // Beating and healthy again → ONE "back to normal".
        $this->beatNow();
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 2);
        Mail::assertSent(EdgeBranchServerAlertMail::class, fn ($m) => $m->kind === 'recovered' && $m->subjectLine() === 'Bingoo: Alpha Branch Branch Server back to normal');
        $this->assertSame(['alert_state' => null, 'alert_sent_at' => null, 'alert_episode_started_at' => null], $this->alertState());
        $this->minute();
        $this->beatNow();
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 2);
    }

    public function test_a_lease_released_after_the_last_beat_is_quiet_and_the_next_beat_resumes_watching(): void
    {
        // The 10 Dec situation: the Branch Server went silent, a person released the lease (Online POS selling again) and
        // disabled its worker. The shop keeps trading with a shift open: the silence is known, so no email.
        $this->openShift();
        $this->lease();
        $this->minute(5);
        $this->updateLease(['released_at' => now(), 'holder' => 'cloud']);
        $this->minute(3);
        $this->watch();
        $this->minute(60);
        $this->watch();
        Mail::assertNothingSent();
        $this->assertNull($this->alertState()['alert_state']);

        // The repaired Branch Server beats again (a beat clears the release), then goes silent with the shop open: alert.
        $this->beatNow();
        $this->updateLease(['released_at' => null]);
        $this->watch();
        $this->minute(3);
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, fn ($m) => $m->kind === 'silent');
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
    }

    public function test_the_nightly_switch_off_is_quiet_but_a_refused_sale_during_the_silence_alerts(): void
    {
        $this->lease();
        $this->minute(30); // PC off, no shift, no refusal
        $this->watch();
        $this->minute(30);
        $this->watch();
        Mail::assertNothingSent();
        $this->assertNull($this->alertState()['alert_state']);

        // Somebody tries to sell on the Online POS: the fence refused it (blocksCloud stamps fenced_at) → alert, no shift needed.
        $this->updateLease(['fenced_at' => now()]);
        $this->minute();
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, fn ($m) => $m->kind === 'silent' && str_contains($m->subjectLine(), 'silent since 5:16 PM'));
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
    }

    public function test_a_sick_branch_server_alerts_after_a_minute_and_recovers_once(): void
    {
        $this->lease(['edge_health' => 'sick', 'edge_health_reason' => 'local database table is damaged']);
        $this->watch();
        Mail::assertNothingSent();
        $this->assertSame('sick_seen', $this->alertState()['alert_state']);

        $this->minute();
        $this->beatNow('sick');
        $this->updateLease(['edge_health_reason' => 'local database table is damaged']);
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
        Mail::assertSent(EdgeBranchServerAlertMail::class, function (EdgeBranchServerAlertMail $m) {
            $html = $m->render();

            return $m->kind === 'sick' && $m->subjectLine() === 'Bingoo: Alpha Branch Branch Server is sick: local database problem'
                && str_contains($html, 'local database table is damaged') && str_contains($html, 'The Online POS keeps selling');
        });

        // Repairing itself: still the same episode (no email); healthy → back to normal.
        $this->minute();
        $this->beatNow('healing');
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
        $this->minute();
        $this->beatNow('ok');
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 2);
        Mail::assertSent(EdgeBranchServerAlertMail::class, fn ($m) => $m->kind === 'recovered');
    }

    public function test_a_short_sick_spell_and_detached_or_never_heard_branches_send_nothing(): void
    {
        // Sick for less than a minute: nothing.
        $this->lease(['edge_health' => 'sick']);
        $this->watch();
        $this->beatNow('ok');
        $this->minute();
        $this->watch();
        Mail::assertNothingSent();
        $this->assertNull($this->alertState()['alert_state']);

        // Detached: silent with the shop open — still nothing (the Owner already decided).
        $this->openShift();
        $this->lease(['detached_at' => now(), 'detached_by_user_id' => $this->users['owner']]);
        $this->minute(10);
        $this->watch();
        Mail::assertNothingSent();

        // Paired but never heard from: not watched.
        $this->lease(['last_heartbeat_at' => null, 'expires_at' => null, 'edge_health' => null, 'edge_health_at' => null]);
        $this->minute(10);
        $this->watch();
        Mail::assertNothingSent();
    }

    public function test_a_failed_send_changes_nothing_and_is_retried_the_next_minute(): void
    {
        $this->openShift();
        $this->lease();
        $this->minute(3);
        Mail::shouldReceive('to')->andThrow(new \Symfony\Component\Mailer\Exception\TransportException('Expected response code "235" but got code "535"'));
        Log::spy();
        $this->watch(1);
        Log::shouldHaveReceived('warning')->withArgs(fn ($m, $c = []) => $m === '[edge-alerts] email NOT sent (retried next minute)' && $c['kind'] === 'silent')->once();
        $this->assertSame(['alert_state' => null, 'alert_sent_at' => null, 'alert_episode_started_at' => null], $this->alertState(), 'no state change');

        Mail::swap(new \Illuminate\Support\Testing\Fakes\MailFake(new \Illuminate\Mail\MailManager(app())));
        $this->minute();
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, 1);
        $this->assertSame('silent', $this->alertState()['alert_state']);
    }

    public function test_recipients_come_from_config_and_the_branch_field_and_none_means_one_log_line(): void
    {
        DB::connection('tenant')->table('branches')->where('id', $this->branchA)->update(['edge_alert_emails' => 'Owner@Shop.test, bad-address, ops@bingoo.test']);
        $this->openShift();
        $this->lease();
        $this->minute(3);
        $this->watch();
        Mail::assertSent(EdgeBranchServerAlertMail::class, fn ($m) => $m->hasTo('owner@shop.test') && $m->hasTo('ops@bingoo.test') && count($m->to) === 2);

        // No recipient anywhere: nothing sent, ONE log line for the episode; its recovery sends nothing either.
        Mail::fake();
        config(['edge.alerts.emails' => '']);
        DB::connection('tenant')->table('branches')->where('id', $this->branchA)->update(['edge_alert_emails' => null]);
        $this->lease();
        $this->minute(3);
        Log::spy();
        $this->watch();
        $this->minute();
        $this->watch();
        Log::shouldHaveReceived('notice')->withArgs(fn ($m) => str_starts_with($m, '[edge-alerts] Branch Server problem, but no alert email is set'))->once();
        $this->beatNow();
        $this->watch();
        Mail::assertNothingSent();
        $this->assertNull($this->alertState()['alert_state']);
    }

    public function test_the_alert_email_field_is_owner_only_validated_and_never_mints_a_config_revision(): void
    {
        $this->makeDevice($this->branchA, 'alert-secret');
        $url = $this->tenantUrl('/settings/offline-edge/branches/' . $this->branchA . '/alert-email');
        $this->grantTo('manager', ['tenant.offline-edge.index', 'tenant.offline-edge.security']);

        $this->assertStringNotContainsString('edge-alert-email-form', (string) $this->asUser('manager')->get($this->tenantUrl('/settings/offline-edge'))->assertOk()->getContent());
        $this->asUser('manager')->post($url, ['alert_emails' => 'x@y.test'])->assertStatus(403);
        // The route permission alone is not enough: the same gate as Detach.
        $this->grantTo('owner', [OfflineEdgeController::ALERT_EMAIL_PERMISSION]);
        $this->asUser('owner')->post($url, ['alert_emails' => 'x@y.test'])->assertStatus(403);
        $this->grantTo('owner', [OfflineEdgeController::DETACH_PERMISSION]);

        $this->asUser('owner')->get($this->tenantUrl('/settings/offline-edge'))->assertOk()->assertSee('edge-alert-email-form', false);
        $this->asUser('owner')->post($url, ['alert_emails' => 'owner@shop.test, not-an-email'])->assertRedirect()->assertSessionHasErrors('alert_emails');
        $this->asUser('owner')->post($url, ['alert_emails' => 'a@s.test,b@s.test,c@s.test,d@s.test,e@s.test,f@s.test'])->assertRedirect()->assertSessionHasErrors('alert_emails');

        $updatedAt = DB::connection('tenant')->table('branches')->where('id', $this->branchA)->value('updated_at');
        $this->minute();
        Log::spy();
        $this->asUser('owner')->post($url, ['alert_emails' => ' Owner@Shop.test ; manager@shop.test '])->assertRedirect()->assertSessionHasNoErrors();
        Log::shouldHaveReceived('info')->withArgs(fn ($m, $c = []) => $m === '[edge-setup-audit] edge.branch.alert_emails_changed' && $c['user_id'] === $this->users['owner'] && $c['count'] === 2)->once();
        $row = DB::connection('tenant')->table('branches')->where('id', $this->branchA)->first(['edge_alert_emails', 'updated_at']);
        $this->assertSame('owner@shop.test, manager@shop.test', $row->edge_alert_emails);
        $this->assertSame($updatedAt, $row->updated_at, 'branches.updated_at untouched: the Branch Server config revision does not move');
        $this->asUser('owner')->get($this->tenantUrl('/settings/offline-edge'))->assertOk()->assertSee('owner@shop.test, manager@shop.test');

        $this->asUser('owner')->post($url, ['alert_emails' => ''])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertNull(DB::connection('tenant')->table('branches')->where('id', $this->branchA)->value('edge_alert_emails'));
    }
}
