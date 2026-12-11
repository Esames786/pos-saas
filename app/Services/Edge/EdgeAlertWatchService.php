<?php

namespace App\Services\Edge;

use App\Mail\EdgeBranchServerAlertMail;
use App\Models\Master\Tenant;
use App\Support\TenantClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;

/**
 * EDGE 0.9.1 (W8, owner 10 Dec 2026) — the Branch Server EMAIL ALERT, Cloud side. Run every minute by `edge:alerts:watch`
 * (Cloud-only scheduler block) for the ACTIVE tenant: one short email per EPISODE plus one "back to normal".
 *
 * Watched: every lease row that has heartbeated at least once and is NOT detached (a detached Branch Server is the Owner's
 * decision — nothing to tell him). Episodes (state on the lease row: alert_state / alert_sent_at / alert_episode_started_at):
 *   SILENT     no heartbeat for more than edge.alerts.silent_after_seconds (120) AND (a shift is open for that branch on the
 *              Cloud OR the Online POS refused a sale since the last heartbeat — fenced_at later than it). A shop that closes
 *              and switches the PC off at night has no open shift and no refusal: nothing is sent.
 *   SICK       the Branch Server reports edge_health = sick (beating) for more than edge.alerts.sick_after_seconds (60),
 *              measured from the first watch that saw it (alert_state = sick_seen).
 *   RECOVERED  after an alerted episode: a fresh beat again and edge_health ok / not reported (healing keeps it open).
 * An open episode ends ONLY with recovery, so it sends at most one alert and one recovery email.
 *
 * Sending is INLINE (Mail::to()->send(), never queued — a tenant context has no jobs table). A failed send changes no state
 * (retried on the next minute, logged); no recipient at all opens the episode silently with one log line (alert_sent_at
 * stays NULL, and its recovery sends nothing). Recipients: edge.alerts.emails (EDGE_ALERT_EMAILS) ∪ the branch's own
 * "Alert email" (branches.edge_alert_emails, Owner-only field on Settings → Offline Edge).
 */
class EdgeAlertWatchService
{
    public const STATE_SICK_SEEN = 'sick_seen';
    public const STATE_SILENT = 'silent';
    public const STATE_SICK = 'sick';

    /** At most this many addresses in one branch's Alert email field. */
    public const MAX_BRANCH_EMAILS = 5;

    public function __construct(private readonly TenantClock $clock)
    {
    }

    /** Is this tenant's schema ready for the watch (both 0.9.1 migrations applied)? */
    public function ready(): bool
    {
        try {
            $s = Schema::connection('tenant');

            return $s->hasColumn('edge_branch_authority_leases', 'alert_state') && $s->hasColumn('edge_branch_authority_leases', 'detached_at');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One watch of the ACTIVE tenant. @return array<string,int> outcome => count
     */
    public function watch(Tenant $tenant): array
    {
        $out = [];
        $conn = DB::connection('tenant');
        $leases = $conn->table('edge_branch_authority_leases')->whereNotNull('last_heartbeat_at')->whereNull('detached_at')->orderBy('branch_id')->get();
        foreach ($leases as $lease) {
            try {
                $result = $this->watchLease($tenant, $lease);
            } catch (\Throwable $e) {
                Log::warning('[edge-alerts] watch failed for one branch (retried next minute)', [
                    'tenant' => $tenant->tenant_code, 'branch_id' => (int) $lease->branch_id, 'error' => mb_substr($e->getMessage(), 0, 300),
                ]);
                $result = 'error';
            }
            $out[$result] = ($out[$result] ?? 0) + 1;
        }

        return $out;
    }

    private function watchLease(Tenant $tenant, object $lease): string
    {
        $conn = DB::connection('tenant');
        $branch = \App\Models\Tenant\Branch::on('tenant')->find((int) $lease->branch_id);
        if (! $branch || (string) $branch->status !== 'active') {
            return 'skipped';
        }
        $now = now();
        $lastBeat = Carbon::parse($lease->last_heartbeat_at);
        $silent = $now->getTimestamp() - $lastBeat->getTimestamp() > max(30, (int) config('edge.alerts.silent_after_seconds', 120));
        $health = $lease->edge_health !== null ? (string) $lease->edge_health : null;
        $state = $lease->alert_state !== null ? (string) $lease->alert_state : null;

        // An OPEN episode: it ends only with recovery (fresh beat, health ok / not reported).
        if ($state === self::STATE_SILENT || $state === self::STATE_SICK) {
            $recovered = ! $silent && ($health === null || $health === \App\Models\Tenant\EdgeBranchAuthorityLease::HEALTH_OK);
            if (! $recovered) {
                return 'open';
            }
            if ($lease->alert_sent_at === null) {
                $this->setState($lease, null, null, null); // nothing was sent → nothing to take back

                return 'closed_quietly';
            }
            if (! $this->send($tenant, $branch, $lease, EdgeBranchServerAlertMail::KIND_RECOVERED, $now, null)) {
                return 'send_failed';
            }
            $this->setState($lease, null, null, null);

            return 'recovered_sent';
        }

        if ($silent) {
            // A person RELEASED the lease after the last beat (`edge:authority:release`, holder back to the Cloud, Online POS
            // open): the silence is known and acknowledged, like a Detach. The next heartbeat undoes a release, and watching
            // resumes with it.
            if ($lease->released_at !== null && Carbon::parse($lease->released_at)->greaterThanOrEqualTo($lastBeat)) {
                return 'silent_released';
            }
            $refused = $lease->fenced_at !== null && Carbon::parse($lease->fenced_at)->greaterThan($lastBeat);
            $shiftOpen = $conn->table('shifts')->where('branch_id', (int) $branch->id)->where('status', 'open')->exists();
            if (! $refused && ! $shiftOpen) {
                return 'silent_quiet'; // the nightly switch-off
            }

            return $this->openEpisode($tenant, $branch, $lease, self::STATE_SILENT, EdgeBranchServerAlertMail::KIND_SILENT, $lastBeat);
        }

        if ($health === \App\Models\Tenant\EdgeBranchAuthorityLease::HEALTH_SICK) {
            if ($state !== self::STATE_SICK_SEEN || $lease->alert_episode_started_at === null) {
                $this->setState($lease, self::STATE_SICK_SEEN, $now, null);

                return 'sick_seen';
            }
            $since = Carbon::parse($lease->alert_episode_started_at);
            if ($now->getTimestamp() - $since->getTimestamp() < max(0, (int) config('edge.alerts.sick_after_seconds', 60))) {
                return 'sick_waiting';
            }

            return $this->openEpisode($tenant, $branch, $lease, self::STATE_SICK, EdgeBranchServerAlertMail::KIND_SICK, $since);
        }

        if ($state === self::STATE_SICK_SEEN) {
            $this->setState($lease, null, null, null); // it got better before anyone needed to know
        }

        return 'ok';
    }

    /** Open an alerted episode: send, then record it. A failed send records nothing (the next minute retries). */
    private function openEpisode(Tenant $tenant, \App\Models\Tenant\Branch $branch, object $lease, string $state, string $kind, Carbon $since): string
    {
        $recipients = $this->recipients($branch);
        if ($recipients === []) {
            Log::notice('[edge-alerts] Branch Server problem, but no alert email is set — nothing sent', [
                'tenant' => $tenant->tenant_code, 'branch_id' => (int) $branch->id, 'episode' => $kind, 'since' => $since->toIso8601String(),
            ]);
            $this->setState($lease, $state, $since, null);

            return 'no_recipient';
        }
        if (! $this->send($tenant, $branch, $lease, $kind, $since, $recipients)) {
            return 'send_failed';
        }
        $this->setState($lease, $state, $since, now());

        return $kind . '_sent';
    }

    /** @param list<string>|null $recipients null = resolve now */
    private function send(Tenant $tenant, \App\Models\Tenant\Branch $branch, object $lease, string $kind, Carbon $since, ?array $recipients): bool
    {
        $recipients ??= $this->recipients($branch);
        if ($recipients === []) {
            return true; // nobody to tell (recovery of an episode whose recipients were removed meanwhile)
        }
        $tz = $this->clock->displayTimezone(null, $branch);
        $local = $since->copy()->setTimezone($tz);
        $sinceText = $local->isSameDay(now()->setTimezone($tz)) ? $local->format('g:i A') : $local->format('j M, g:i A');
        try {
            Mail::to($recipients)->send(new EdgeBranchServerAlertMail(
                kind: $kind,
                brand: (string) config('saas.brand_name', 'Bingoo'),
                businessName: (string) $tenant->business_name,
                branchName: (string) $branch->name,
                sinceText: $sinceText,
                reason: $lease->edge_health_reason !== null ? (string) $lease->edge_health_reason : null,
                pageUrl: $this->pageUrl($tenant),
            ));
            Log::info('[edge-alerts] email sent', ['tenant' => $tenant->tenant_code, 'branch_id' => (int) $branch->id, 'kind' => $kind, 'recipients' => count($recipients)]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('[edge-alerts] email NOT sent (retried next minute)', [
                'tenant' => $tenant->tenant_code, 'branch_id' => (int) $branch->id, 'kind' => $kind, 'error' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return false;
        }
    }

    private function setState(object $lease, ?string $state, ?Carbon $episodeStart, ?Carbon $sentAt): void
    {
        // Query builder, never the model: only the three alert columns move (no updated_at, nothing a heartbeat writes).
        DB::connection('tenant')->table('edge_branch_authority_leases')->where('id', (int) $lease->id)->update([
            'alert_state' => $state,
            'alert_episode_started_at' => $episodeStart?->copy()->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
            'alert_sent_at' => $sentAt?->copy()->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s'),
        ]);
    }

    /** @return list<string> lower-cased, valid, unique: EDGE_ALERT_EMAILS ∪ the branch's Alert email field */
    public function recipients(\App\Models\Tenant\Branch $branch): array
    {
        return self::parseEmails((string) config('edge.alerts.emails', '') . ',' . (string) ($branch->getAttribute('edge_alert_emails') ?? ''));
    }

    /** @return list<string> */
    public static function parseEmails(?string $list): array
    {
        $out = [];
        foreach (preg_split('/[\s,;]+/', (string) $list) ?: [] as $email) {
            $email = strtolower(trim($email));
            if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
                $out[$email] = true;
            }
        }

        return array_keys($out);
    }

    private function pageUrl(Tenant $tenant): ?string
    {
        $domain = $tenant->domains()->where('is_primary', true)->value('domain')
            ?? $tenant->domains()->value('domain');
        if (! $domain) {
            return null;
        }
        $scheme = parse_url((string) config('app.url', ''), PHP_URL_SCHEME) ?: 'https';

        return $scheme . '://' . $domain . '/settings/offline-edge';
    }
}
