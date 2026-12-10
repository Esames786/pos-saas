<?php

namespace App\Http\Controllers\Tenant;

use App\Contracts\Edge\CounterSetupRenderer;
use App\Http\Controllers\Controller;
use App\Models\Master\EdgeDevice;
use App\Models\Master\EdgeSetupSession;
use App\Models\Tenant\Branch;
use App\Services\Edge\Cloud\CounterSetupRendererAdapter;
use App\Services\Edge\Cloud\DeviceProfileService;
use App\Services\Edge\Cloud\EdgeSetupException;
use App\Services\Edge\Cloud\QrSvg;
use App\Services\Edge\Cloud\ReleaseRegistry;
use App\Services\Edge\Cloud\SetupSessionService;
use App\Services\Edge\EdgePairingService;
use App\Services\Edge\OfflineEdgeEntitlementService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;

/**
 * OFFLINE-EDGE-ENTITLEMENT-1 + BRANCH-DEVICE-PAIRING-1 (+HARDEN-1) — the entitled Settings
 * page (generate code / download) AND a security-management path (cancel code / revoke
 * device) that stays reachable even after entitlement is removed or the rollout flag is off.
 *
 * EDGE 0.9 (stream C) adds: "Download Branch Server Setup" (the latest SIGNED, registered release zip — gate 3),
 * "Set up a Branch Server" (a one-time setup code for the setup wizard, K2), per-device install/update status, version,
 * LAN profile, "Update now" + maintenance window (K4/K5/K6), and the per-branch counter setup script, phone page and CA
 * download (K7).
 *
 * Gating summary:
 *   index / generate / download / setup-code / update-now / maintenance-window / counter-setup / phone / ca
 *                               → entitlement + rollout (assertSetupAccessAllowed) + route permission
 *   setup-code                  → additionally tenant.offline-edge.security (in-controller)
 *   security / cancel / revoke / setup-code cancel → permission + ownership ONLY (security controls)
 *   detach / reattach (0.9.1)   → OWNER-ONLY permission (route name == permission, re-checked here); no entitlement gate
 *   ca-public                   → a 30-minute signed URL issued by the phone page (public CA material only)
 */
class OfflineEdgeController extends Controller
{
    public const SECURITY_PERMISSION = 'tenant.offline-edge.security';
    public const CA_LINK_TTL_MINUTES = 30;

    public function __construct(
        private readonly OfflineEdgeEntitlementService $entitlement,
        private readonly EdgePairingService $pairing,
        private readonly SetupSessionService $setup,
        private readonly DeviceProfileService $profiles,
        private readonly ReleaseRegistry $releases,
    ) {}

    public function index(Request $request)
    {
        $this->entitlement->assertSetupAccessAllowed();

        // The setup page never carries a pairing code — the code is rendered ONCE, directly
        // in the generate POST response (see generatePairingCode). This avoids the session
        // flash entirely, which under concurrent same-session generate requests could be
        // clobbered by the losing request's session write (BOOTSTRAP preflight finding).
        return $this->renderSetupPage(securityOnly: false);
    }

    /**
     * Security-management view — permission-gated only (NO entitlement / rollout gate), so an
     * Owner can always revoke a device / cancel a code after entitlement is removed, the
     * subscription lapses, or EDGE_FEATURE_ENABLED is turned off. Generation/download controls
     * are never rendered here.
     */
    public function security(Request $request)
    {
        return $this->renderSetupPage(securityOnly: true);
    }

    /**
     * "Download Branch Server Setup" — the latest published STABLE release (signature + manifest verified at publish
     * time; size + SHA-256 re-verified here before a byte is sent). Falls back to the legacy configured installer path.
     */
    public function download(Request $request)
    {
        $this->entitlement->assertSetupAccessAllowed();

        if (! $this->entitlement->installerIsAvailable()) {
            throw \App\Exceptions\OfflineEdgeAccessException::installerNotAvailable();
        }

        $release = $this->releases->latestServable();
        if ($release) {
            if (! $this->releases->integrityOk($release)) {
                abort(409, 'The Branch Server package on the Cloud failed its integrity check. Contact support.');
            }

            return response()->download((string) $this->releases->absolutePath($release), ReleaseRegistry::downloadName($release), [
                'Content-Type'          => 'application/zip',
                'X-Edge-Release-Sha256' => $release->zip_sha256,
            ]);
        }

        $path    = config('app.edge_installer_path');
        $version = $this->entitlement->installerVersion();
        $name    = 'BingooEdgeSetup' . ($version ? '-' . $version : '') . '.exe';

        return response()->download($path, $name);
    }

    /** Generate a fresh six-digit code for a branch (shown ONCE). Entitlement + rollout required. */
    public function generatePairingCode(Request $request, Branch $branch)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $this->assertEligibleBranch($branch);

        $result = $this->pairing->generateCode(app('tenant'), $branch, (int) auth('tenant')->id());

        // Render the six-digit code ONCE, directly in this POST response — never via session
        // flash (race-safe under concurrent generation) and never in a URL. no-store headers
        // stop a Back/bfcache/proxy from re-surfacing it; a refresh re-POSTs → 409 ALREADY_ACTIVE
        // (the code is not retrievable again).
        return $this->renderSetupPage(
            securityOnly: false,
            newCode: $result['code'],
            newCodeBranch: $branch->id,
            newCodeExpires: $result['expires_at'],
        );
    }

    /**
     * EDGE 0.9 (K2) — "Set up a Branch Server": a one-time 10-character setup code for the setup wizard (60 min), shown
     * ONCE in this POST response (no-store; never flashed, never in a URL). Requires tenant.offline-edge.security.
     */
    public function generateSetupCode(Request $request, Branch $branch)
    {
        $this->entitlement->assertSetupAccessAllowed();
        abort_unless((bool) auth('tenant')->user()?->can(self::SECURITY_PERMISSION), 403, 'Permission denied.');
        abort_unless($branch->status === 'active', 404);

        try {
            $r = $this->setup->create(app('tenant'), $branch, (int) auth('tenant')->id());
        } catch (EdgeSetupException $e) {
            return redirect(url('/settings/offline-edge'))->withErrors(['setup' => $e->getMessage()]);
        }

        return $this->renderSetupPage(securityOnly: false, setupCode: [
            'display'    => $r['display'],
            'branch_id'  => (int) $branch->id,
            'branch'     => $branch->name,
            'mode'       => $r['mode'],
            'expires_at' => $r['expires_at'],
            'cloud_url'  => $this->profiles->cloudUrl(),
        ]);
    }

    /**
     * EDGE 0.9 (owner, 21 Nov 2026) — the OPTIONAL, default-OFF Automatic Offline Takeover branch setting. Only a holder of
     * tenant.offline-edge.security may change it; switching it OFF is always possible (security control, no entitlement
     * gate), switching it ON additionally needs the entitlement + rollout. Audited; delivered to the appliance by the next
     * config revision (branches.updated_at is part of the bootstrap source watermark).
     */
    public function autoTakeover(Request $request, Branch $branch)
    {
        abort_unless((bool) auth('tenant')->user()?->can(self::SECURITY_PERMISSION), 403, 'Permission denied.');
        $data = $request->validate([
            'enabled'       => ['required', 'boolean'],
            'after_seconds' => ['required_if:enabled,1', 'nullable', 'integer', 'min:180', 'max:3600'],
        ]);
        $enabled = (bool) $data['enabled'];
        if ($enabled) {
            $this->entitlement->assertSetupAccessAllowed();
        }
        $before = \App\Services\Edge\EdgeBootstrapService::autoTakeoverSetting($branch);
        $after = $enabled ? (int) $data['after_seconds'] : (int) ($data['after_seconds'] ?? $before['after_seconds']);
        $branch->forceFill([
            'edge_auto_takeover_enabled'        => $enabled,
            'edge_auto_takeover_after_seconds'  => max(180, min(3600, $after)),
            'edge_auto_takeover_set_by_user_id' => (int) auth('tenant')->id(),
            'edge_auto_takeover_set_at'         => now(),
        ])->save();

        \Illuminate\Support\Facades\Log::info('[edge-setup-audit] edge.branch.auto_takeover_changed', [
            'tenant_id' => app('tenant')->id, 'branch_id' => $branch->id, 'user_id' => (int) auth('tenant')->id(),
            'enabled' => $enabled, 'after_seconds' => (int) $branch->edge_auto_takeover_after_seconds,
            'previous_enabled' => $before['enabled'], 'previous_after_seconds' => $before['after_seconds'],
        ]);

        return redirect($this->backTo())->with('status', $enabled
            ? 'Automatic Offline Takeover is ON for ' . $branch->name . ' (after ' . (int) $branch->edge_auto_takeover_after_seconds . ' seconds). The Branch Server applies it on its next refresh — only where its own switch allows it.'
            : 'Automatic Offline Takeover is OFF for ' . $branch->name . '.');
    }

    /* ── EDGE 0.9.1 (K2, owner 10 Dec 2026): Detach / Re-attach a branch's Branch Server ───────────────────────────── */

    public const DETACH_PERMISSION = 'tenant.offline-edge.detach';
    public const REATTACH_PERMISSION = 'tenant.offline-edge.reattach';
    /** EDGE 0.9.1 (W8) — the branch's Branch Server "Alert email" field (route permission; the controller adds Detach's). */
    public const ALERT_EMAIL_PERMISSION = 'tenant.offline-edge.alert-email';
    /** Granted to the Owner role ONLY (TenantProvisioner's Owner list; never copied to a template / demo role). */
    public const OWNER_ONLY_PERMISSIONS = [self::DETACH_PERMISSION, self::REATTACH_PERMISSION, self::ALERT_EMAIL_PERMISSION];
    /** The word the Owner types to detach a Branch Server that is selling offline right now. */
    public const DETACH_TYPED_WORD = 'DETACH';

    /**
     * Detach: the Online POS stops waiting for this branch's Branch Server (a broken or switched-off PC can never pause it).
     * Owner-only (route permission == route name, + the same check here), CSRF, a browser confirm, and — while the Branch
     * Server is selling offline — a typed DETACH. Its offline sales still reach the Cloud. Audited.
     */
    public function detach(Request $request, Branch $branch)
    {
        abort_unless((bool) auth('tenant')->user()?->can(self::DETACH_PERMISSION), 403, 'Permission denied.');
        $data = $request->validate([
            'reason'       => ['nullable', 'string', 'max:190'],
            'confirm_text' => ['nullable', 'string', 'max:40'],
        ]);
        $device = $this->pairing->activeDeviceForBranch((int) app('tenant')->id, (int) $branch->id);
        $typed = strtoupper(trim((string) ($data['confirm_text'] ?? ''))) === self::DETACH_TYPED_WORD;
        $leases = app(\App\Services\Edge\EdgeAuthorityLeaseService::class);
        try {
            $result = $leases->detach((int) $branch->id, (string) ($device?->public_uuid ?? ''), (int) auth('tenant')->id(), $data['reason'] ?? null, $typed);
        } catch (\RuntimeException $e) {
            return redirect($this->backTo())->withErrors(['detach' => match ($e->getMessage()) {
                \App\Services\Edge\EdgeAuthorityLeaseService::DETACH_NEEDS_TYPED_CONFIRMATION => 'The Branch Server of ' . $branch->name
                    . ' is selling offline right now. To detach it anyway, type ' . self::DETACH_TYPED_WORD . ' in the box. Its offline sales will still reach the Cloud.',
                \App\Services\Edge\EdgeAuthorityLeaseService::DETACH_ALREADY_DETACHED => $branch->name . ' is already detached.',
                \App\Services\Edge\EdgeAuthorityLeaseService::DETACH_NO_BRANCH_SERVER => 'No Branch Server is paired to ' . $branch->name . '.',
                default => 'Could not detach: ' . $e->getMessage(),
            }]);
        }

        \Illuminate\Support\Facades\Log::info('[edge-setup-audit] edge.branch.detached', [
            'tenant_id' => app('tenant')->id, 'branch_id' => $branch->id, 'user_id' => (int) auth('tenant')->id(),
            'device' => $device?->public_uuid, 'reason' => $data['reason'] ?? null, 'was_selling_offline' => $result['was_edge_holder'],
            'typed_confirmation' => $typed, 'last_heartbeat_at' => $result['last_heartbeat_at'],
        ]);

        return redirect($this->backTo())->with('status', $branch->name . ' is detached from its Branch Server. The Online POS keeps selling, even if the Branch Server goes quiet.'
            . ($result['was_edge_holder'] ? ' The offline sales on the Branch Server will still reach the Cloud.' : '')
            . ' Press Re-attach when the Branch Server is fixed.');
    }

    /**
     * Re-attach: the Branch Server protects offline selling again. Never refused for silence — the Owner is WARNED when its
     * last message is more than 2 minutes old (the Online POS keeps selling until the Branch Server's next message). Audited.
     */
    public function reattach(Request $request, Branch $branch)
    {
        abort_unless((bool) auth('tenant')->user()?->can(self::REATTACH_PERMISSION), 403, 'Permission denied.');
        $leases = app(\App\Services\Edge\EdgeAuthorityLeaseService::class);
        try {
            $result = $leases->reattach((int) $branch->id, (int) auth('tenant')->id());
        } catch (\RuntimeException $e) {
            return redirect($this->backTo())->withErrors(['detach' => $e->getMessage() === \App\Services\Edge\EdgeAuthorityLeaseService::REATTACH_NOT_DETACHED
                ? $branch->name . ' is not detached.'
                : 'Could not re-attach: ' . $e->getMessage()]);
        }
        $silent = $result['silent_seconds'];
        $warn = $silent === null || $silent > \App\Services\Edge\EdgeAuthorityLeaseService::SILENT_AFTER_SECONDS;

        \Illuminate\Support\Facades\Log::info('[edge-setup-audit] edge.branch.reattached', [
            'tenant_id' => app('tenant')->id, 'branch_id' => $branch->id, 'user_id' => (int) auth('tenant')->id(),
            'last_heartbeat_at' => $result['last_heartbeat_at'], 'silent_seconds' => $silent, 'warned' => $warn,
        ]);

        $redirect = redirect($this->backTo())->with('status', $branch->name . ' is re-attached to its Branch Server.');
        if ($warn) {
            $redirect->with('warning', $silent === null
                ? 'The Branch Server of ' . $branch->name . ' has not sent any message yet. The Online POS keeps selling; protection starts when the Branch Server connects.'
                : 'The Branch Server of ' . $branch->name . ' has been silent since ' . $this->localTime(now()->subSeconds($silent))
                    . '. The Online POS keeps selling for now; protection starts again with its next message. If it stays switched off, detach it again.');
        }

        return $redirect;
    }

    /**
     * EDGE 0.9.1 (W8) — the branch's "Alert email": who gets the Branch Server email (silent while the shop is open / sick /
     * back to normal), besides EDGE_ALERT_EMAILS. Owner-only: the route permission AND Detach's (the same gate). Up to
     * MAX_BRANCH_EMAILS addresses, comma / semicolon / space separated; empty removes them. Stored on branches.edge_alert_emails
     * with the query builder — branches.updated_at is NOT touched, so no Branch Server config revision is minted. Audited.
     */
    public function alertEmail(Request $request, Branch $branch)
    {
        abort_unless((bool) auth('tenant')->user()?->can(self::DETACH_PERMISSION), 403, 'Permission denied.');
        $data = $request->validate(['alert_emails' => ['nullable', 'string', 'max:500']]);
        $raw = trim((string) ($data['alert_emails'] ?? ''));
        $entries = $raw === '' ? [] : array_values(array_filter(preg_split('/[\s,;]+/', $raw) ?: [], fn ($e) => $e !== ''));
        $emails = \App\Services\Edge\EdgeAlertWatchService::parseEmails($raw);
        $max = \App\Services\Edge\EdgeAlertWatchService::MAX_BRANCH_EMAILS;
        if (count($emails) !== count(array_unique(array_map('strtolower', $entries)))) {
            return redirect($this->backTo())->withInput()->withErrors(['alert_emails' => 'One of the alert emails is not a valid email address.']);
        }
        if (count($emails) > $max) {
            return redirect($this->backTo())->withInput()->withErrors(['alert_emails' => "At most {$max} alert emails per branch."]);
        }
        $value = $emails === [] ? null : implode(', ', $emails);
        \Illuminate\Support\Facades\DB::connection('tenant')->table('branches')->where('id', (int) $branch->id)->update(['edge_alert_emails' => $value]);

        \Illuminate\Support\Facades\Log::info('[edge-setup-audit] edge.branch.alert_emails_changed', [
            'tenant_id' => app('tenant')->id, 'branch_id' => $branch->id, 'user_id' => (int) auth('tenant')->id(), 'count' => count($emails),
        ]);

        return redirect($this->backTo())->with('status', $value === null
            ? 'Alert email removed for ' . $branch->name . '.'
            : 'Alert email saved for ' . $branch->name . '. We email ' . $value . ' if its Branch Server goes silent while the shop is open, or gets sick — and again when it is fine.');
    }

    /**
     * The one plain-language status line per paired branch (owner's rule: an 8th-class reader understands it). Precedence:
     * Detached → Not heard from yet → Silent since (no message for 2 minutes) → Unknown (old version: no health in its
     * messages) → Healthy / Sick: reason / Repairing itself.
     *
     * @param  \Illuminate\Support\Collection<int,string>  $names  user id => name
     * @return array{state:string, text:string, badge:string, note:?string, detached:bool, selling_offline:bool, silent:bool, detach_reason:?string}
     */
    public static function serverStatus(?\App\Models\Tenant\EdgeBranchAuthorityLease $lease, $names, string $tz): array
    {
        $at = fn ($t) => $t ? $t->copy()->setTimezone($tz)->format('j M, g:i A') : '';
        $out = ['note' => null, 'detached' => false, 'selling_offline' => false, 'silent' => false, 'detach_reason' => null];
        if ($lease && $lease->isDetached()) {
            $who = $lease->detached_by_user_id ? ($names[$lease->detached_by_user_id] ?? null) : null;

            return ['state' => 'detached', 'text' => 'Detached by ' . ($who ?: 'the owner') . ' at ' . $at($lease->detached_at),
                'badge' => 'bg-secondary-subtle text-secondary', 'detached' => true,
                'note' => 'The Online POS keeps selling and never waits for this Branch Server.',
                'detach_reason' => $lease->detach_reason ? (string) $lease->detach_reason : null,
                'silent' => $lease->last_heartbeat_at === null
                    || now()->getTimestamp() - $lease->last_heartbeat_at->getTimestamp() > \App\Services\Edge\EdgeAuthorityLeaseService::SILENT_AFTER_SECONDS,
                'silent_since' => $lease->last_heartbeat_at ? $at($lease->last_heartbeat_at) : null] + $out;
        }
        $out['selling_offline'] = $lease !== null && $lease->holder === \App\Models\Tenant\EdgeBranchAuthorityLease::HOLDER_EDGE;
        if ($out['selling_offline']) {
            $out['note'] = 'Selling offline now — the Online POS is paused for this branch until the Branch Server returns to Online.';
        }
        if (! $lease || $lease->last_heartbeat_at === null) {
            return ['state' => 'waiting', 'text' => 'Not heard from yet', 'badge' => 'bg-secondary-subtle text-secondary'] + $out;
        }
        $age = now()->getTimestamp() - $lease->last_heartbeat_at->getTimestamp();
        if ($age > \App\Services\Edge\EdgeAuthorityLeaseService::SILENT_AFTER_SECONDS) {
            return ['state' => 'silent', 'text' => 'Silent since ' . $at($lease->last_heartbeat_at) . ' (no message for more than 2 minutes)',
                'badge' => 'bg-danger-subtle text-danger', 'silent' => true, 'silent_since' => $at($lease->last_heartbeat_at)] + $out;
        }
        $healthAge = $lease->edge_health_at ? $lease->last_heartbeat_at->getTimestamp() - $lease->edge_health_at->getTimestamp() : null;
        if ($lease->edge_health === null || $healthAge === null || $healthAge > \App\Services\Edge\EdgeAuthorityLeaseService::SILENT_AFTER_SECONDS) {
            return ['state' => 'unknown', 'text' => 'Unknown (old Branch Server version)', 'badge' => 'bg-secondary-subtle text-secondary'] + $out;
        }

        return match ((string) $lease->edge_health) {
            \App\Models\Tenant\EdgeBranchAuthorityLease::HEALTH_OK => ['state' => 'healthy', 'text' => 'Healthy', 'badge' => 'bg-success-subtle text-success'] + $out,
            \App\Models\Tenant\EdgeBranchAuthorityLease::HEALTH_HEALING => ['state' => 'repairing', 'text' => 'Repairing itself', 'badge' => 'bg-warning-subtle text-warning',
                'note' => $out['note'] ?? 'The Online POS keeps selling.'] + $out,
            default => ['state' => 'sick', 'text' => 'Sick: ' . ($lease->edge_health_reason ?: 'its database has a problem'), 'badge' => 'bg-danger-subtle text-danger',
                'note' => $out['note'] ?? 'The Online POS keeps selling.'] + $out,
        };
    }

    private function localTime($instant): string
    {
        $tz = app(\App\Support\TenantClock::class)->displayTimezone(auth('tenant')->user());

        return $instant->copy()->setTimezone($tz)->format('j M, g:i A');
    }

    /** Cancel a branch's live setup code and any unexpired setup token. SECURITY control. */
    public function cancelSetupCode(Request $request, Branch $branch)
    {
        $this->setup->cancel(app('tenant'), (int) $branch->id, (int) auth('tenant')->id());

        return redirect($this->backTo())->with('status', 'Setup code cancelled.');
    }

    /** Cancel a live code. SECURITY control — no entitlement/flag dependency. */
    public function cancelPairingCode(Request $request, Branch $branch)
    {
        $this->pairing->cancelCode(app('tenant'), $branch, (int) auth('tenant')->id());

        return redirect($this->backTo())->with('status', 'Pairing code cancelled.');
    }

    /** Revoke a paired device. SECURITY control — no entitlement/flag dependency. */
    public function revokeDevice(Request $request, EdgeDevice $edgeDevice)
    {
        abort_unless((int) $edgeDevice->tenant_id === (int) app('tenant')->id, 404);

        $this->pairing->revokeDevice(
            app('tenant'),
            $edgeDevice,
            (int) auth('tenant')->id(),
            $request->string('reason')->limit(190, '')->value() ?: null,
        );

        return redirect($this->backTo())->with('status', 'Edge device revoked.');
    }

    /** EDGE 0.9 (K6) — "Update now": the appliance applies the latest signed release on its next check (standby only). */
    public function updateNow(Request $request, EdgeDevice $edgeDevice)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $device = $this->ownedActiveDevice($edgeDevice);
        $this->profiles->requestUpdateNow($device, (int) auth('tenant')->id());

        return redirect(url('/settings/offline-edge'))->with('status', 'Update requested. The Branch Server installs it on its next check while it is on standby.');
    }

    /** EDGE 0.9 (K6) — the device's auto-update maintenance window (branch business timezone); empty = 03:00–05:00. */
    public function maintenanceWindow(Request $request, EdgeDevice $edgeDevice)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $device = $this->ownedActiveDevice($edgeDevice);
        $data = $request->validate([
            'start' => ['nullable', 'date_format:H:i', 'required_with:end'],
            'end'   => ['nullable', 'date_format:H:i', 'required_with:start', 'different:start'],
        ]);
        $this->profiles->setMaintenanceWindow($device, $data['start'] ?? null, $data['end'] ?? null, (int) auth('tenant')->id());

        return redirect(url('/settings/offline-edge'))->with('status', 'Maintenance window saved.');
    }

    /** EDGE 0.9 (K7) — the per-branch Windows counter setup script (CA trust, hosts line, shortcuts, TLS check). */
    public function counterSetup(Request $request, Branch $branch)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $device = $this->deviceWithLanProfile($branch);
        $renderer = $this->renderer();
        if (! $renderer) {
            return redirect(url('/settings/offline-edge'))->withErrors(['counter' => 'Counter setup is not available on this Cloud yet.']);
        }
        try {
            $script = $renderer->renderWindows($this->profiles->lanProfile($device), url('/pos'), (string) $branch->name);
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return redirect(url('/settings/offline-edge'))->withErrors(['counter' => 'Counter setup could not be built: ' . $e->getMessage()]);
        }
        $name = CounterSetupRendererAdapter::fileNameFor($renderer, (string) $branch->name, (int) $branch->id);

        return response($script, 200, [
            'Content-Type'        => 'text/plain; charset=utf-8',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control'       => 'no-store, private, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** EDGE 0.9 (K7) — phone onboarding: QR codes for the CA download (signed Cloud link) and the IP login URL. */
    public function phone(Request $request, Branch $branch)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $device = $this->deviceWithLanProfile($branch);
        $profile = $this->profiles->lanProfile($device);
        $profile['branch_name'] = (string) $branch->name;
        $profile['ca_download_url'] = URL::temporarySignedRoute('offline-edge.ca.public', now()->addMinutes(self::CA_LINK_TTL_MINUTES), [
            // {subdomain} is bound to null for dispatch (AppServiceProvider) — derive it from the tenant host instead.
            'subdomain' => Str::beforeLast($request->getHost(), '.' . config('tenancy.tenant_base_domain')),
            'branch'    => (int) $branch->id,
            'fp'        => substr((string) $device->lan_ca_sha256, 0, 16),
        ]);

        $renderer = $this->renderer();
        try {
            $onboarding = $renderer ? $renderer->phoneOnboarding($profile) : [];
        } catch (\InvalidArgumentException|\RuntimeException $e) {
            return redirect(url('/settings/offline-edge'))->withErrors(['phone' => 'Phone onboarding could not be built: ' . $e->getMessage()]);
        }
        // Stream D's partial renders its own QR codes from its phoneOnboarding() shape (qr_text, ca{…}, branch_server{…}).
        $useStreamDPartial = view()->exists('tenant.offline-edge.partials.phone-onboarding') && isset($onboarding['qr_text'], $onboarding['login_url']);
        $host = str_contains((string) $profile['lan_ip'], ':') ? '[' . $profile['lan_ip'] . ']' : (string) $profile['lan_ip'];
        $onboarding += [
            'login_url'       => 'https://' . $host . ':' . (int) $profile['https_port'] . '/edge/local/login',
            'ca_download_url' => $profile['ca_download_url'],
            'ca_sha256'       => (string) $profile['ca_sha256'],
            'steps'           => self::defaultPhoneSteps(),
        ];

        $response = response()->view('tenant.offline-edge.phone', [
            'branch'      => $branch,
            'profile'     => $profile,
            'onboarding'  => $onboarding,
            'loginQr'     => $useStreamDPartial ? null : QrSvg::encode((string) $onboarding['login_url'])->svg(220, 'Branch Server login (IP address)'),
            'caQr'        => ! $useStreamDPartial && ! empty($onboarding['ca_download_url']) ? QrSvg::encode((string) $onboarding['ca_download_url'])->svg(220, 'Branch CA certificate download') : null,
            'caTtl'       => self::CA_LINK_TTL_MINUTES,
            'hasPartial'  => $useStreamDPartial,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');

        return $response;
    }

    /* ── EDGE 0.9 (owner, 21 Nov 2026): self-service "Install Offline Counter" ─────────────────────────────────── */

    public const COUNTER_INSTALL_PERMISSION = 'tenant.offline-edge.counter-install';

    /** The page behind the Online POS "Install Offline Counter" entry: the user's OWN branch only. */
    public function counterInstall(Request $request)
    {
        $this->entitlement->assertSetupAccessAllowed();
        $user = auth('tenant')->user();
        $context = null;
        $problem = null;
        try {
            $context = app(\App\Services\Edge\Cloud\CounterBundleService::class)->contextFor(app('tenant'), $user);
        } catch (EdgeSetupException $e) {
            $problem = $e->getMessage();
        }
        if ($context && ! $this->renderer()) {
            $problem = 'Counter setup is not available on this Cloud yet.';
        }

        $response = response()->view('tenant.offline-edge.counter-install', [
            'context'   => $context,
            'problem'   => $problem,
            'canEnroll' => $context !== null && \App\Support\EdgeUserAuthz::isEdgeLoginEligible($user),
            'enrollmentKeyId' => $this->profiles->enrollmentKeyId(),
            'user'      => $user,
        ]);
        $response->headers->set('Cache-Control', 'no-store, private, max-age=0');

        return $response;
    }

    /** GET — the counter setup for the user's own branch (signed bundle, no enrollment). */
    public function counterInstallSetup(Request $request)
    {
        return $this->counterInstallDownload($request, false);
    }

    /** POST — the same, plus ONE enrollment assertion for the requesting user THEMSELVES (15 min, audited). */
    public function counterInstallMyEnrollment(Request $request)
    {
        return $this->counterInstallDownload($request, true);
    }

    private function counterInstallDownload(Request $request, bool $withSelfEnrollment)
    {
        $user = auth('tenant')->user();
        abort_unless((bool) $user?->can(self::COUNTER_INSTALL_PERMISSION), 403, 'Permission denied.');
        $this->entitlement->assertSetupAccessAllowed();
        $bundles = app(\App\Services\Edge\Cloud\CounterBundleService::class);
        try {
            ['branch' => $branch, 'device' => $device] = $bundles->contextFor(app('tenant'), $user);
            $renderer = $this->renderer();
            if (! $renderer) {
                throw EdgeSetupException::of(EdgeSetupException::NOT_CONFIGURED, 'Counter setup is not available on this Cloud yet.');
            }
            // Stream D's WPF wizard (Install / Repair / Remove, CA confirmation gate, signed profile, own Edge PIN).
            $context = $bundles->wizardContext(app('tenant'), $user, $branch, $device, url('/pos'), $withSelfEnrollment);
            try {
                $script = $renderer->renderWindowsWizard($this->profiles->lanProfile($device), url('/pos'), (string) $branch->name, $context);
            } catch (\InvalidArgumentException|\RuntimeException $e) {
                throw EdgeSetupException::of(EdgeSetupException::LAN_PROFILE_INVALID, 'Counter setup could not be built: ' . $e->getMessage());
            }
        } catch (EdgeSetupException $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $e->getMessage(), 'code' => $e->setupCode] + $e->context, $e->httpStatus());
            }

            return redirect(url('/pos/offline-counter'))->withErrors(['counter' => $e->getMessage()]);
        }

        // Carries a single-use 15-minute assertion when $withSelfEnrollment: never cacheable, only in this user's response.
        return response($script, 200, [
            'Content-Type'           => 'text/plain; charset=utf-8',
            'Content-Disposition'    => 'attachment; filename="' . CounterSetupRendererAdapter::wizardFileNameFor($renderer, (string) $branch->name, (int) $branch->id) . '"',
            'Cache-Control'          => 'no-store, private, max-age=0',
            'Pragma'                 => 'no-cache',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** EDGE 0.9 (K7) — the branch CA certificate (PEM) for manual installation on a counter PC. */
    public function caCertificate(Request $request, Branch $branch)
    {
        $this->entitlement->assertSetupAccessAllowed();

        return $this->caResponse($this->deviceWithLanProfile($branch), $branch);
    }

    /** EDGE 0.9 (K7) — the same CA behind the phone page's signed link (no login; fingerprint must still be current). */
    public function caCertificatePublic(Request $request, $branch)
    {
        $branchModel = Branch::find((int) $branch);
        abort_unless($branchModel && $branchModel->status === 'active', 404);
        $device = $this->pairing->activeDeviceForBranch((int) app('tenant')->id, (int) $branchModel->id);
        abort_unless($device && $device->hasLanProfile(), 404);
        abort_unless(hash_equals(substr((string) $device->lan_ca_sha256, 0, 16), (string) $request->query('fp', '')), 410, 'This link is out of date. Open the phone page again.');

        return $this->caResponse($device, $branchModel);
    }

    /* ── helpers ─────────────────────────────────────────────────────────── */

    private function caResponse(EdgeDevice $device, Branch $branch)
    {
        $name = 'bingoo-branch-ca.crt';   // the file name stream D's counter setup and phone steps refer to

        return response((string) $device->lan_ca_pem, 200, [
            'Content-Type'        => 'application/x-x509-ca-cert',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
            'Cache-Control'       => 'no-store, private, max-age=0',
            'X-Content-Type-Options' => 'nosniff',
            'X-Edge-CA-Sha256'    => (string) $device->lan_ca_sha256,
        ]);
    }

    /** The K7 renderer: a container binding when present, else stream D's class when it exists (adapted), else null. */
    private function renderer(): ?CounterSetupRenderer
    {
        return CounterSetupRendererAdapter::resolve();
    }

    private function ownedActiveDevice(EdgeDevice $device): EdgeDevice
    {
        abort_unless((int) $device->tenant_id === (int) app('tenant')->id, 404);
        abort_if($device->isRevoked() || (int) $device->active_slot !== EdgeDevice::ACTIVE_SLOT, 404);

        return $device;
    }

    private function deviceWithLanProfile(Branch $branch): EdgeDevice
    {
        abort_unless($branch->status === 'active', 404);
        $device = $this->pairing->activeDeviceForBranch((int) app('tenant')->id, (int) $branch->id);
        abort_unless($device !== null, 404, 'No Branch Server is paired to this branch.');
        abort_unless($device->hasLanProfile(), 409, 'The Branch Server has not reported its LAN address and certificate yet.');

        return $device;
    }

    /** @return array<string, list<string>> */
    public static function defaultPhoneSteps(): array
    {
        return [
            'android' => [
                'Scan the first QR code and download the certificate.',
                'Settings → Security → Encryption & credentials → Install a certificate → CA certificate → choose the downloaded file.',
                'Scan the second QR code to open the Branch Server login page.',
            ],
            'ios' => [
                'Scan the first QR code in Safari and allow the profile download.',
                'Settings → General → VPN & Device Management → install the downloaded profile.',
                'Settings → General → About → Certificate Trust Settings → turn on full trust for the Bingoo branch CA.',
                'Scan the second QR code to open the Branch Server login page.',
            ],
        ];
    }

    /** Per-branch device + live-code state (master joined to tenant branches in memory). */
    private function branchState(): array
    {
        $tenant   = app('tenant');
        $branches = Branch::where('status', 'active')->orderBy('name')->get();
        $devices  = EdgeDevice::active()->where('tenant_id', $tenant->id)->get()->keyBy('branch_id');
        $latest   = $this->releases->latestServable();
        // EDGE 0.9.1 (K1/K2) — the Cloud's lease per branch, for the one-line Branch Server status + Detach / Re-attach.
        try {
            $leases = \App\Models\Tenant\EdgeBranchAuthorityLease::on('tenant')->whereIn('branch_id', $branches->pluck('id'))->get()->keyBy('branch_id');
        } catch (\Throwable $e) {
            $leases = collect();
        }
        $names = \App\Models\Tenant\User::on('tenant')->whereIn('id', $leases->pluck('detached_by_user_id')->filter()->unique()->values())->pluck('name', 'id');
        $tz = app(\App\Support\TenantClock::class)->displayTimezone(auth('tenant')->user());

        $rows = $branches->map(function (Branch $b) use ($tenant, $devices, $latest, $leases, $names, $tz) {
            $liveCode = $this->pairing->liveCodeForBranch($tenant->id, $b->id);
            $device = $devices->get($b->id);
            $setup = $this->setup->liveSessionForBranch((int) $tenant->id, (int) $b->id);

            return [
                'id'            => $b->id,
                'name'          => $b->name,
                'lifecycle'     => $b->local_edge_status,
                'device'        => $device,
                // W-G1 — the build the appliance reported on its heartbeat (read-only facts; null = nothing reported yet).
                'build'         => $device ? $this->buildFacts($device) : null,
                'has_live_code' => (bool) $liveCode,
                'code_expires'  => $liveCode?->expires_at,
                // EDGE 0.9 — setup code, install/update status, LAN profile, update offer, maintenance window.
                'setup_live'    => $setup !== null,
                'setup_expires' => $setup?->code_expires_at,
                'status'        => $device ? $this->deviceStatus($device, $latest) : null,
                'window'        => $device ? $this->profiles->maintenanceWindow($device, $b) : null,
                'lan_ready'     => $device ? $device->hasLanProfile() : false,
                'auto_takeover' => \App\Services\Edge\EdgeBootstrapService::autoTakeoverSetting($b),
                // EDGE 0.9.1 — Healthy / Sick / Repairing / Silent since / Detached by / Unknown (only for a paired branch).
                'server'        => $device ? self::serverStatus($leases->get($b->id), $names, $tz) : null,
                // EDGE 0.9.1 (W8) — the branch's Alert email (Owner-only field; NULL until set, or before the migration).
                'alert_emails'  => $b->getAttribute('edge_alert_emails'),
            ];
        });

        return [
            'branchRows'    => $rows,
            'deviceLimit'   => $this->pairing->deviceLimit($tenant),
            'activeDevices' => $this->pairing->activeDeviceCount($tenant->id),
            'latestRelease' => $latest,
        ];
    }

    /** @return array<string, mixed> */
    private function deviceStatus(EdgeDevice $device, $latest): array
    {
        $current = $this->releases->deviceVersion($device);

        return [
            'phase'            => $device->install_phase,
            'ok'               => $device->install_ok,
            'message'          => $device->install_message,
            'reported_at'      => $device->install_reported_at,
            'version'          => $current,
            'last_seen'        => $device->last_authenticated_at,
            'update_available' => $latest && ($current === null || version_compare($latest->version, $current, '>')) ? $latest->version : null,
            'update_requested' => $device->update_now_requested_at,
            'lan_hostname'     => $device->lan_hostname,
            'lan_ip'           => $device->lan_ip,
            'lan_port'         => $device->lan_https_port,
            'lan_ca_sha256'    => $device->lan_ca_sha256,
            'lan_reported_at'  => $device->lan_reported_at,
        ];
    }

    /**
     * W-F VERSION REPORTING (W-G1 display) — what the appliance last reported about itself, as recorded by
     * EdgeAuthorityLeaseService::recordBuildReport on the master device row: `app_version` / `schema_version` (the widened
     * pairing-era columns), the canonical build block in `compatibility_manifest` (edge_app_version, git_commit,
     * bootstrap_schema, applied_edge_schema_version, capabilities …; the compatibility-report endpoint writes the
     * `*_version` aliases) and `build_reported_at` / `compatibility_reported_at`. Nothing here is invented: a fact the
     * appliance did not report renders as a dash, and a device that never reported renders "not reported yet".
     *
     * @return array{app_version:?string, git_commit:?string, bootstrap_schema:?string, applied_edge_schema:?string, capabilities:list<string>, reported_at:?\Illuminate\Support\Carbon}|null
     */
    private function buildFacts(EdgeDevice $device): ?array
    {
        $manifest = is_array($device->compatibility_manifest) ? $device->compatibility_manifest : [];
        $str = function (string ...$keys) use ($manifest): ?string {
            foreach ($keys as $k) {
                $v = $manifest[$k] ?? null;
                if (is_scalar($v) && trim((string) $v) !== '') {
                    return trim((string) $v);
                }
            }

            return null;
        };
        $capabilities = array_values(array_filter(array_map(
            fn ($c) => is_scalar($c) ? trim((string) $c) : '',
            is_array($manifest['capabilities'] ?? null) ? $manifest['capabilities'] : []
        ), fn ($c) => $c !== ''));
        $reportedAt = $device->build_reported_at ?? $device->compatibility_reported_at;

        $facts = [
            'app_version'         => $device->app_version ?: $str('edge_app_version', 'artifact_version'),
            'git_commit'          => $str('git_commit'),
            'bootstrap_schema'    => $str('bootstrap_schema', 'bootstrap_schema_version') ?: ($device->schema_version ?: null),
            'applied_edge_schema' => $str('applied_edge_schema_version', 'edge_schema_version'),
            'capabilities'        => $capabilities,
            'reported_at'         => $reportedAt,
        ];

        $reported = $reportedAt !== null || $facts['app_version'] || $facts['git_commit'] || $facts['bootstrap_schema']
            || $facts['applied_edge_schema'] || $capabilities !== [];

        return $reported ? $facts : null;
    }

    /**
     * Render the setup/security page. When $newCode / $setupCode is supplied (only on the generate POST responses) the
     * plaintext code is shown ONCE and the response is marked no-store so no cache/back/bfcache can re-surface it. The
     * codes are never written to the session.
     */
    private function renderSetupPage(bool $securityOnly, ?string $newCode = null, ?int $newCodeBranch = null, ?string $newCodeExpires = null, ?array $setupCode = null)
    {
        $user = auth('tenant')->user();
        $response = response()->view('tenant.offline-edge.index', array_merge($this->branchState(), [
            'securityOnly'       => $securityOnly,
            'installerAvailable' => $securityOnly ? false : $this->entitlement->installerIsAvailable(),
            'installerVersion'   => $securityOnly ? null : $this->entitlement->installerVersion(),
            'newCode'            => $newCode,
            'newCodeBranch'      => $newCodeBranch,
            'newCodeExpires'     => $newCodeExpires,
            'setupCode'          => $setupCode,
            'canSecurity'        => (bool) $user?->can(self::SECURITY_PERMISSION),
            // EDGE 0.9.1 (K2) — Owner-only buttons.
            'canDetach'          => (bool) $user?->can(self::DETACH_PERMISSION),
            'canReattach'        => (bool) $user?->can(self::REATTACH_PERMISSION),
            'detachWord'         => self::DETACH_TYPED_WORD,
            'rendererAvailable'  => $this->renderer() !== null,
            'enrollmentKeyId'    => $this->profiles->enrollmentKeyId(),
            // SWITCHOVER AUTO-RECONCILE (24 Nov 2026): read-only list of what the Cloud fixed by itself after an offline period.
            'switchoverFixes'    => $securityOnly ? [] : app(\App\Services\Edge\EdgeSwitchoverReportService::class)->recent(),
            'switchoverTz'       => app(\App\Support\TenantClock::class)->displayTimezone($user),
        ]));

        if ($newCode !== null || $setupCode !== null) {
            $response->headers->set('Cache-Control', 'no-store, private, max-age=0');
            $response->headers->set('Pragma', 'no-cache');
            $response->headers->set('Expires', '0');
        }

        return $response;
    }

    /** Return to the setup page when reachable, else the security page. */
    private function backTo(): string
    {
        return $this->entitlement->tenantHasOfflineEdgeAccess() && $this->entitlement->featureIsEnabled()
            ? url('/settings/offline-edge')
            : url('/settings/offline-edge/security');
    }

    private function assertEligibleBranch(Branch $branch): void
    {
        abort_unless(
            in_array($branch->local_edge_status, [Branch::STATUS_INACTIVE, Branch::STATUS_PENDING], true),
            422,
        );
    }
}
