{{--
  OFFLINE EDGE — P4 §11: the ONE operator/admin health page on the Branch Server.

  Same report as `php artisan edge:local:health` (EdgeApplianceHealthService). The cashier reads the headline
  (Ready as warm standby / Local Mode active / issues); the supervisor reads the sections: services, Cloud
  connectivity, authority state, binding, warm-standby freshness, sync outbox + permanent failures, print worker
  and printers, backup recency, updater/version, gateway certificate. NON-SECRET: no password, secret, key, token,
  hash or raw payload is ever rendered. Server-rendered (works with NO Internet); refreshes itself. 0.9.1 K8: ONE small
  inline script (no external file, works offline) polls /edge/local/pos/authority/switch-status — rendered ONLY while a
  Switch to Offline is in progress (the idle page carries no script); without scripts the 30 s refresh shows the same status.
--}}
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="30">
    <title>Bingoo Edge — Status</title>
    <link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%23CAA23F'/%3E%3Cpath d='M18 14h17c8 0 13 4 13 10 0 4-2 7-6 8 5 1 8 5 8 10 0 7-6 12-15 12H18z' fill='%23fff'/%3E%3C/svg%3E">{{-- W1: inline icon — no /favicon.ico 404 on the appliance --}}
    <style>
        :root { --bg:#0f172a; --panel:#1e293b; --panel2:#172033; --line:#334155; --ink:#e2e8f0; --muted:#94a3b8; --accent:#4f46e5; --ok:#16a34a; --warn:#d97706; --danger:#dc2626; }
        * { box-sizing:border-box; }
        body { margin:0; font-family:system-ui,Segoe UI,sans-serif; background:var(--bg); color:var(--ink); min-height:100vh; display:flex; flex-direction:column; }
        header { background:var(--panel); border-bottom:1px solid var(--line); padding:.5rem .9rem; display:flex; align-items:center; gap:.75rem; flex-wrap:wrap; }
        header h1 { font-size:1.05rem; margin:0; }
        header .who { color:var(--muted); font-size:.8rem; }
        header .spacer { flex:1; }
        a.navbtn, button { font:inherit; color:var(--ink); cursor:pointer; border:1px solid var(--line); background:transparent; border-radius:8px; padding:.5rem .8rem; text-decoration:none; }
        main { padding:1rem; display:grid; grid-template-columns: repeat(auto-fill, minmax(340px, 1fr)); gap:1rem; }
        .headline { grid-column: 1 / -1; background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:1rem 1.2rem; display:flex; align-items:center; gap:1rem; flex-wrap:wrap; }
        .headline .big { font-size:1.4rem; font-weight:600; }
        .pill { display:inline-block; border-radius:999px; padding:.3rem .8rem; font-weight:600; font-size:.85rem; border:1px solid var(--line); }
        .pill.STANDBY_READY { background:rgba(22,163,74,.2); border-color:var(--ok); color:#86efac; }
        .pill.LOCAL_ACTIVE { background:rgba(79,70,229,.25); border-color:var(--accent); color:#c7d2fe; }
        .pill.TRANSITION { background:rgba(217,119,6,.2); border-color:var(--warn); color:#fcd34d; }
        .pill.DEGRADED, .pill.NOT_BOUND { background:rgba(220,38,38,.2); border-color:var(--danger); color:#fca5a5; }
        .card { background:var(--panel); border:1px solid var(--line); border-radius:12px; padding:.9rem 1rem; }
        .card h2 { margin:0 0 .6rem; font-size:.95rem; color:var(--muted); text-transform:uppercase; letter-spacing:.04em; }
        dl { display:grid; grid-template-columns: max-content 1fr; gap:.3rem .8rem; margin:0; font-size:.88rem; }
        dt { color:var(--muted); }
        dd { margin:0; word-break:break-word; }
        .ok { color:#86efac; } .warn { color:#fcd34d; } .bad { color:#fca5a5; }
        ul.problems { margin:.4rem 0 0; padding-left:1.2rem; }
        ul.problems li { color:#fcd34d; margin:.15rem 0; }
        table { width:100%; border-collapse:collapse; font-size:.85rem; }
        th, td { padding:.35rem .45rem; border-bottom:1px solid var(--line); text-align:left; }
        th { color:var(--muted); font-weight:500; font-size:.72rem; text-transform:uppercase; }
        .muted { color:var(--muted); font-size:.8rem; }
    </style>
</head>
<body>
<header>
    <h1>Branch Server status</h1>
    <span class="who">Branch #{{ $branchId }} · {{ $userName }}</span>
    <span class="spacer"></span>
    <a class="navbtn" id="pos-link" href="{{ url('/edge/local/pos') }}">Back to POS</a>
    <form method="POST" action="{{ url('/edge/local/logout') }}" style="margin:0">@csrf<button>Logout</button></form>
</header>
<main>
    <section class="headline">
        <span class="pill {{ $report['status'] }}" id="status-pill">{{ str_replace('_', ' ', $report['status']) }}</span>
        <span class="big">{{ $report['status_label'] }}</span>
        <span class="muted">as of {{ $report['generated_at'] }} · auto-refresh 30s · automatic failover: {{ ($report['auto_failover_enabled'] ?? false) ? 'ON (optional automatic takeover after a sustained Cloud loss)' : 'off (supervised takeover only)' }}</span>
        @if($report['problems'] !== [])
            <ul class="problems" id="problems">
                @foreach($report['problems'] as $p)
                    <li>{{ $p }}</li>
                @endforeach
            </ul>
        @else
            <span class="ok">No problems reported.</span>
        @endif
    </section>

    {{-- KHATRI OWNER CONTROL (21 Nov 2026): the simplest usable Offline experience over the EXISTING engine — one block that
         says who sells now and offers the two supervised actions. Refusals are the engine's own words; nothing is bypassed. --}}
    @php
        $ctl = session('authority_control');
        $auth = (array) ($report['authority'] ?? []);
        $isLocal = in_array((string) ($auth['state'] ?? ''), ['local_active', 'handing_back'], true);
        $canControl = (bool) auth('tenant')->user()?->can(\App\Http\Controllers\Edge\EdgeLocalAuthorityControlController::PERMISSION);
        $blockedGates = is_array($auth['gates'] ?? null) && ! isset($auth['gates']['error']) ? array_keys(array_filter($auth['gates'], fn ($ok) => ! $ok)) : [];
        $connOk = in_array((string) ($auth['connection_state'] ?? ''), ['online', 'connection_restored'], true);
        $printers = (array) ($report['print']['printers'] ?? []);
        $printersReachable = count(array_filter($printers, function ($p) {
            $r = is_array($p) ? ($p['reachability'] ?? null) : null;
            $s = is_array($r) ? (string) ($r['status'] ?? $r['state'] ?? $r['result'] ?? '') : (string) $r;
            return $s === 'reachable';
        }));
        // Computed here, not inline: a Blade directive glued to the preceding word (no non-word boundary before the
        // "@") is not compiled and was rendered literally on the Khatri status page (21 Nov 2026).
        $printerText = count($printers) . ' configured' . (count($printers) > 0 ? ' · ' . $printersReachable . ' reachable' : '');
        // EDGE 0.9 (stream B): the optional Automatic Offline Takeover - effective state + the last automatic decision.
        $autoTk = (array) ($report['auto_takeover'] ?? []);
        $autoTkText = ! empty($autoTk['enabled'])
            ? 'ON after ' . (int) ($autoTk['after_seconds'] ?? 300) . ' s of lost Cloud connection'
            : 'OFF' . (! empty($autoTk['cloud_enabled']) && empty($autoTk['allowed']) ? ' (on for the branch on the Cloud, not allowed on this Branch Server)' : '');
        $autoTkLast = ! empty($autoTk['last_decision']) ? 'last decision ' . $autoTk['last_decision'] . (! empty($autoTk['last_reasons']) ? ': ' . $autoTk['last_reasons'] : '') . (! empty($autoTk['last_decision_at']) ? ' (' . $autoTk['last_decision_at'] . ')' : '') : '';
        // 0.9.1 K8: the Switch to Offline completes by itself. The safe moment (AUTHORITY_TAKEOVER_SAFE) is reached by the Cloud's
        // cooperative hand-over or the countdown, and stale data is a warning — neither blocks the button. Any other open gate is
        // shown as the ONE thing a person must do.
        try {
            $sw = app(\App\Services\Edge\EdgeOfflineSwitchService::class)->status();
        } catch (\Throwable $e) {
            $sw = null;
        }
        $swView = is_array($sw['switch'] ?? null) ? $sw['switch'] : null;
        $swActive = (bool) ($swView['active'] ?? false);
        $swShow = $swView !== null && ($swActive || in_array($swView['status'] ?? null, ['done', 'failed', 'cancelled'], true));
        $swClass = $swActive ? 'warn' : (($swView['status'] ?? null) === 'done' ? 'ok' : 'bad');
        $swCountdown = ! empty($swView['countdown']) ? 'Time left: ' . $swView['countdown'] : '';
        $hardBlocked = array_values(array_diff($blockedGates, ['AUTHORITY_TAKEOVER_SAFE', 'STANDBY_FRESH_ENOUGH']));
        $staleWarn = in_array('STANDBY_FRESH_ENOUGH', $blockedGates, true);
        $firstAction = null;
        foreach (\App\Services\Edge\EdgeOfflineSwitchService::ACTIONS as $g => $a) {
            if (in_array($g, $hardBlocked, true)) {
                $firstAction = $a ?? 'the local database is being checked / repaired — the switch waits for it by itself';
                break;
            }
        }
        $readinessText = $hardBlocked === []
            ? 'ready — Switch to Offline completes by itself' . ($staleWarn ? ' (warning: the menu / stock copy may not be the very latest — the switch still goes ahead)' : '')
            : 'needs: ' . $firstAction . ' (' . implode(', ', $hardBlocked) . ')';
        $returnEnabled = $isLocal || $swActive;
        // 0.9.1 K2: the Owner DETACHED this Branch Server on the Cloud — say so instead of the readiness line; no switch then.
        try {
            $detachedNow = app(\App\Services\Edge\EdgeAuthorityService::class)->detachment();
        } catch (\Throwable $e) {
            $detachedNow = null;
        }
        $readinessClass = $hardBlocked === [] ? ($staleWarn ? 'warn' : 'ok') : 'bad';
        if ($detachedNow !== null) {
            $readinessText = \App\Services\Edge\EdgeAuthorityService::detachedMessage($detachedNow, true);
            $readinessClass = 'bad';
        }
    @endphp
    <section class="headline" id="selling-authority" style="flex-direction:column;align-items:stretch;gap:.6rem">
        <h2 style="margin:0;font-size:.95rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em">Selling authority</h2>
        @if(is_array($ctl))
            <div id="authority-control-result" role="alert" class="{{ $ctl['ok'] ? 'ok' : 'bad' }}" style="border:1px solid currentColor;border-radius:8px;padding:.5rem .8rem">{{ $ctl['message'] }} <span class="muted">({{ $ctl['at'] }})</span></div>
        @endif
        <dl>
            <dt>Internet / Cloud</dt><dd class="{{ $connOk ? 'ok' : 'warn' }}">{{ $auth['connection_state'] ?? 'unknown' }} @if(!empty($auth['last_heartbeat_ack_at']))<span class="muted">· last Cloud acknowledgement {{ $auth['last_heartbeat_ack_at'] }}</span>@endif</dd>
            <dt>Who sells now</dt><dd class="{{ $isLocal ? 'warn' : 'ok' }}"><strong>{{ $isLocal ? 'This Branch Server — OFFLINE (Local Mode)' : 'Cloud — ONLINE POS' }}</strong> <span class="muted">· {{ str_replace('_', ' ', (string) ($report['status'] ?? '')) }}</span></dd>
            <dt>Offline readiness</dt><dd id="offline-readiness" class="{{ $readinessClass }}">{{ $readinessText }}</dd>
            <dt>Return readiness</dt><dd class="{{ empty($auth['handback_blockers']) ? 'ok' : 'warn' }}">{{ empty($auth['handback_blockers']) ? ($isLocal ? 'ready — sync clean, Cloud reachable' : 'n/a — the Cloud sells now') : 'blocked: ' . implode(', ', (array) $auth['handback_blockers']) }}</dd>
            <dt>Configuration / stock freshness</dt><dd class="{{ (($report['freshness']['config']['ok'] ?? false) && ($report['freshness']['stock']['ok'] ?? false)) ? 'ok' : 'warn' }}">config {{ ($report['freshness']['config']['ok'] ?? false) ? 'fresh' : 'stale/unknown' }} (rev {{ $report['freshness']['config']['applied_revision'] ?? '—' }}) · stock {{ ($report['freshness']['stock']['ok'] ?? false) ? 'fresh' : 'stale/unknown' }}</dd>
            <dt>Sync to Cloud</dt><dd class="{{ (($report['sync']['outbox_pending'] ?? 0) + ($report['sync']['outbox_failed_permanent'] ?? 0)) > 0 ? 'warn' : 'ok' }}">pending {{ $report['sync']['outbox_pending'] ?? '—' }} · in flight {{ $report['sync']['outbox_leased'] ?? '—' }} · needs attention {{ $report['sync']['outbox_failed_permanent'] ?? '—' }}</dd>
            <dt>Printers</dt><dd>{{ $printerText }}</dd>
            <dt>Automatic Offline Takeover</dt><dd id="auto-takeover" class="{{ ! empty($autoTk['enabled']) ? 'warn' : 'muted' }}">{{ $autoTkText }}@if($autoTkLast !== '')<div class="muted">{{ $autoTkLast }}</div>@endif</dd>
        </dl>
        {{-- 0.9.1 K8: live status of a Switch to Offline (server-rendered now; the script below keeps it current). --}}
        <div id="switch-status" role="status" data-active="{{ $swActive ? '1' : '0' }}" class="{{ $swClass }}" style="border:1px solid currentColor;border-radius:8px;padding:.5rem .8rem;{{ $swShow ? '' : 'display:none' }}">
            <strong id="switch-status-message">{{ $swView['message'] ?? '' }}</strong>
            <div id="switch-status-countdown" style="font-size:1.3rem;font-weight:600;{{ $swCountdown === '' ? 'display:none' : '' }}">{{ $swCountdown }}</div>
            <div id="switch-status-action" class="bad" style="{{ empty($swView['action']) ? 'display:none' : '' }}">{{ $swView['action'] ?? '' }}</div>
            <div id="switch-status-warnings" class="warn" style="{{ empty($swView['warnings']) ? 'display:none' : '' }}">{{ implode(' ', (array) ($swView['warnings'] ?? [])) }}</div>
        </div>
        @if($canControl)
            <div style="display:flex;gap:.8rem;flex-wrap:wrap;align-items:center">
                <form method="POST" action="{{ url('/edge/local/pos/authority/switch-offline') }}" style="margin:0" onsubmit="return confirm('Switch this branch to OFFLINE?\n\nPress once. The Branch Server finishes the switch by itself: at once while the Cloud still answers, otherwise when the countdown ends. Cashiers then use the BINGOO Offline POS.');">
                    @csrf<input type="hidden" name="confirm" value="yes">
                    <button type="submit" id="btn-switch-offline" style="background:rgba(79,70,229,.25);border-color:var(--accent);font-weight:600;padding:.7rem 1.2rem" @disabled($isLocal || $swActive || $detachedNow !== null)>{{ $swActive ? 'Switching to Offline…' : 'Switch to Offline' }}</button>
                </form>
                <form method="POST" action="{{ url('/edge/local/pos/authority/return-online') }}" style="margin:0" onsubmit="return confirm('Return this branch to ONLINE?\n\nWhile a Switch to Offline is still running this cancels it. Otherwise the Branch Server will refuse while any sale is still syncing or the Cloud is not reachable. Close the Edge shift first. Cashiers then go back to the BINGOO Online POS.');">
                    @csrf<input type="hidden" name="confirm" value="yes">
                    <button type="submit" id="btn-return-online" style="background:rgba(22,163,74,.2);border-color:var(--ok);font-weight:600;padding:.7rem 1.2rem" @disabled(! $returnEnabled)>Return to Online</button>
                </form>
                <span class="muted">Supervised only — a person presses once, the Branch Server completes it. No automatic failover, no stale override here.</span>
            </div>
        @else
            <span class="muted">Switching this branch Offline / Online needs the Offline Edge security permission ({{ \App\Http\Controllers\Edge\EdgeLocalAuthorityControlController::PERMISSION }}) — ask the owner.</span>
        @endif
    </section>

    {{-- EDGE 0.9 (stream B) — SOFTWARE UPDATE: what runs, what the Cloud offers, what the updater did last, and "Update now".
         Read-only status from the auto-update state file (non-secret). The button only RECORDS a request; the BingooEdgeUpdater
         task applies it through the same gate as a maintenance-window update (standby only, nothing waiting to sync, signed +
         verified package, health check, rollback). Values are computed here, never inline next to a word (Khatri 21 Nov lesson). --}}
    @php
        try {
            $au = app(\App\Services\Edge\AutoUpdate\EdgeAutoUpdateService::class)->status();
        } catch (\Throwable $e) {
            $au = null;
        }
        $auCtl = session('auto_update_control');
        $auAvailable = is_array($au) && is_array($au['available'] ?? null) ? (string) ($au['available']['version'] ?? '') : '';
        $auLast = is_array($au) && is_array($au['last_result'] ?? null) ? $au['last_result'] : null;
        $auLastText = $auLast ? (str_replace('_', ' ', (string) ($auLast['result'] ?? '')) . (! empty($auLast['version']) ? ' · ' . $auLast['version'] : '') . ' · ' . (string) ($auLast['at'] ?? '')) : 'no update has run yet';
        $auLastClass = $auLast ? (in_array($auLast['result'] ?? '', ['updated', 'up_to_date', 'available'], true) ? 'ok' : (in_array($auLast['result'] ?? '', ['rolled_back', 'update_failed', 'refused', 'error'], true) ? 'bad' : 'warn')) : 'muted';
        $auWaiting = is_array($au) && is_array($au['gate'] ?? null) && ! ($au['gate']['allowed'] ?? false) && $auAvailable !== '' ? array_column((array) ($au['gate']['reasons'] ?? []), 'detail') : [];
        $auNow = is_array($au) && is_array($au['update_now'] ?? null) ? $au['update_now'] : null;
        $auNowText = $auNow ? 'requested by ' . (string) ($auNow['requested_by'] ?? '?') . ' at ' . (string) ($auNow['requested_at'] ?? '') : 'not requested';
        $auWindowText = is_array($au) ? (string) ($au['window']['describe'] ?? '') : '';
        $auCanRequest = $canControl && ! $isLocal && $au !== null && ($au['enabled'] ?? false);
    @endphp
    <section class="headline" id="software-update" style="flex-direction:column;align-items:stretch;gap:.6rem">
        <h2 style="margin:0;font-size:.95rem;color:var(--muted);text-transform:uppercase;letter-spacing:.04em">Software update</h2>
        @if(is_array($auCtl))
            <div id="auto-update-control-result" role="alert" class="{{ $auCtl['ok'] ? 'ok' : 'bad' }}" style="border:1px solid currentColor;border-radius:8px;padding:.5rem .8rem">{{ $auCtl['message'] }} <span class="muted">({{ $auCtl['at'] }})</span></div>
        @endif
        @if($au === null)
            <span class="muted">Update status unavailable.</span>
        @else
            <dl>
                <dt>Installed version</dt><dd id="update-current">{{ $au['current_version'] }}</dd>
                <dt>Available version</dt><dd id="update-available" class="{{ $auAvailable !== '' ? 'warn' : 'ok' }}">{{ $auAvailable !== '' ? $auAvailable . ' (signed, verified before install)' : 'none — up to date' }}</dd>
                <dt>Automatic updates</dt><dd>{{ ($au['enabled'] ?? false) ? 'on — only while the Cloud sells and nothing is waiting to sync' : 'off on this Branch Server' }}</dd>
                <dt>Maintenance window</dt><dd>{{ $auWindowText }}</dd>
                <dt>Last check</dt><dd>{{ $au['last_check_at'] ?? 'never' }}</dd>
                <dt>Last result</dt><dd id="update-last-result" class="{{ $auLastClass }}">{{ $auLastText }}@if(!empty($auLast['message']))<div class="muted">{{ $auLast['message'] }}</div>@endif</dd>
                <dt>Update now</dt><dd>{{ $auNowText }}</dd>
                @if($auWaiting !== [])
                    <dt>Waiting for</dt><dd class="warn">{{ implode('; ', $auWaiting) }}</dd>
                @endif
            </dl>
            @if($auCanRequest)
                <form method="POST" action="{{ url('/edge/local/pos/updates/update-now') }}" style="margin:0" onsubmit="return confirm('Update this Branch Server now?\n\nIt runs only while the Cloud sells (standby) and nothing is waiting to sync. The Branch Server restarts its services for a minute or two and checks itself afterwards; a failed update is rolled back automatically.');">
                    @csrf<input type="hidden" name="confirm" value="yes">
                    <button type="submit" id="btn-update-now" style="font-weight:600;padding:.6rem 1.1rem">Update now</button>
                    <span class="muted">Skips only the maintenance window — never the safety checks.</span>
                </form>
            @elseif($canControl && $isLocal)
                <span class="muted">Updates are paused while this Branch Server sells (Local Mode).</span>
            @endif
        @endif
    </section>

    <section class="card">
        <h2>Cloud connection &amp; authority</h2>
        <dl>
            <dt>Authority</dt><dd>{{ $report['authority']['state'] ?? '—' }} @if(!empty($report['authority']['state_reason']))<span class="muted">· {{ $report['authority']['state_reason'] }}</span>@endif</dd>
            <dt>Connection</dt><dd class="{{ in_array($report['authority']['connection_state'] ?? '', ['online','connection_restored'], true) ? 'ok' : 'warn' }}">{{ $report['authority']['connection_state'] ?? '—' }} @if(!empty($report['authority']['connection_state_since']))<span class="muted">since {{ $report['authority']['connection_state_since'] }}</span>@endif</dd>
            <dt>Last Cloud acknowledgement</dt><dd>{{ $report['authority']['last_heartbeat_ack_at'] ?? 'never' }} @if(isset($report['authority']['last_heartbeat_ack_age_seconds']))<span class="muted">({{ $report['authority']['last_heartbeat_ack_age_seconds'] }}s ago)</span>@endif</dd>
            <dt>Heartbeat failures / acks</dt><dd>{{ $report['authority']['consecutive_failures'] ?? 0 }} / {{ $report['authority']['consecutive_acks'] ?? 0 }}</dd>
            @if(!empty($report['authority']['handback_blockers']))
                <dt>Handback blocked by</dt><dd class="warn">{{ implode(', ', $report['authority']['handback_blockers']) }}</dd>
            @endif
        </dl>
        @if(!empty($report['authority']['gates']) && !isset($report['authority']['gates']['error']))
            <table style="margin-top:.6rem">
                <thead><tr><th>Takeover gate</th><th>State</th></tr></thead>
                <tbody>
                @foreach($report['authority']['gates'] as $gate => $ok)
                    <tr><td>{{ $gate }}</td><td class="{{ $ok ? 'ok' : 'bad' }}">{{ $ok ? 'pass' : 'blocked' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section class="card">
        <h2>Binding &amp; runtime</h2>
        <dl>
            <dt>Bound</dt><dd class="{{ ($report['binding']['bound'] ?? false) ? 'ok' : 'bad' }}">{{ ($report['binding']['bound'] ?? false) ? 'yes' : 'no' }}</dd>
            <dt>Tenant / branch</dt><dd>{{ $report['binding']['tenant_code'] ?? '—' }} · #{{ $report['binding']['branch_id'] ?? '—' }}</dd>
            <dt>Device</dt><dd>{{ $report['binding']['device_uuid'] ?? '—' }} <span class="{{ ($report['binding']['device_identity_matches'] ?? false) ? 'ok' : 'bad' }}">({{ ($report['binding']['device_identity_configured'] ?? false) ? 'identity configured' : 'identity missing' }})</span></dd>
            <dt>Activation epoch</dt><dd>{{ $report['binding']['activation_epoch'] ?? '—' }}</dd>
            <dt>Enrolled local users</dt><dd>{{ $report['binding']['enrolled_local_users'] ?? 0 }}</dd>
            <dt>Schema</dt><dd class="{{ ($report['binding']['schema_compatible'] ?? false) ? 'ok' : 'bad' }}">{{ $report['binding']['bootstrap_schema'] ?? '—' }} / {{ $report['binding']['config_schema_version'] ?? '—' }}</dd>
            <dt>Edge version</dt><dd>{{ $report['runtime']['edge_app_version'] }} · PHP {{ $report['runtime']['php_version'] }} · {{ $report['runtime']['packaged_artifact'] ? 'packaged artifact' : 'development tree' }}</dd>
            <dt>Active runtime</dt><dd>{{ $report['update']['active_version_pointer'] ?? '—' }} · update key {{ $report['update']['public_key_configured'] ? 'ok' : 'missing' }}</dd>
            <dt>Local database</dt><dd class="{{ $report['database']['reachable'] ? 'ok' : 'bad' }}">{{ $report['database']['reachable'] ? 'reachable' : 'unreachable' }} · {{ $report['database']['database'] ?? '' }} @ {{ $report['database']['host'] ?? '' }}</dd>
        </dl>
    </section>

    <section class="card">
        <h2>Warm-standby freshness</h2>
        <table>
            <thead><tr><th>Cache</th><th>State</th><th>Refreshed</th></tr></thead>
            <tbody>
            @foreach(['config' => 'Configuration', 'stock' => 'Official stock', 'returnable' => 'Returnable sales', 'supplier_finance' => 'Supplier finance', 'purchase_return' => 'Purchase returns'] as $key => $label)
                @php($f = $report['freshness'][$key] ?? null)
                <tr>
                    <td>{{ $label }}</td>
                    <td class="{{ ($f['ok'] ?? false) ? 'ok' : 'warn' }}">{{ $f === null ? '—' : (($f['ok'] ?? false) ? 'current' : 'stale') }}@if(!empty($f['reasons']))<div class="muted">{{ implode('; ', $f['reasons']) }}</div>@endif @if(!empty($f['note']))<div class="warn">{{ $f['note'] }}</div>@endif</td>
                    <td class="muted">{{ $f['refreshed_at'] ?? '—' }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </section>

    <section class="card">
        <h2>Sync to Cloud</h2>
        <dl>
            <dt>Pending</dt><dd class="{{ ($report['sync']['outbox_pending'] ?? 0) > 0 ? 'warn' : 'ok' }}">{{ $report['sync']['outbox_pending'] ?? '—' }}</dd>
            <dt>In flight</dt><dd>{{ $report['sync']['outbox_leased'] ?? '—' }}</dd>
            <dt>Waiting to retry</dt><dd class="{{ ($report['sync']['outbox_waiting_retry'] ?? 0) > 0 ? 'warn' : 'ok' }}">{{ $report['sync']['outbox_waiting_retry'] ?? '—' }}</dd>
            <dt>Permanently refused</dt><dd class="{{ ($report['sync']['outbox_failed_permanent'] ?? 0) > 0 ? 'bad' : 'ok' }}">{{ $report['sync']['outbox_failed_permanent'] ?? '—' }}</dd>
            <dt>Acknowledged</dt><dd>{{ $report['sync']['outbox_acknowledged'] ?? '—' }}</dd>
            <dt>Last acknowledged</dt><dd>{{ $report['sync']['last_acknowledged_at'] ?? 'never' }}</dd>
            <dt>Last clean reconciliation</dt><dd>{{ $report['sync']['reconcile_clean_at'] ?? 'never' }}</dd>
        </dl>
        @if(!empty($report['sync']['permanent_failures']))
            <table style="margin-top:.6rem">
                <thead><tr><th>Event</th><th>Family</th><th>Reason</th></tr></thead>
                <tbody>
                @foreach($report['sync']['permanent_failures'] as $pf)
                    <tr><td>{{ $pf['uuid'] }}</td><td>{{ $pf['family'] }}</td><td class="bad">{{ $pf['error'] }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
        @if(!empty($report['sync']['waiting_retry']))
            <p class="muted" style="margin-top:.6rem">Not accepted by the Cloud yet — tried again by itself; every other event is still sent.</p>
            <table>
                <thead><tr><th>Event</th><th>Family</th><th>Tries</th><th>Cloud's reason</th><th>Next try</th></tr></thead>
                <tbody>
                @foreach($report['sync']['waiting_retry'] as $wr)
                    <tr><td>{{ $wr['uuid'] }}</td><td>{{ $wr['family'] }}</td><td>{{ $wr['attempts'] }}</td><td class="warn">{{ $wr['error'] }}</td><td class="muted">{{ $wr['retry_at'] ?? '—' }}</td></tr>
                @endforeach
                </tbody>
            </table>
        @endif
    </section>

    <section class="card">
        <h2>Services</h2>
        <table>
            <thead><tr><th>Service</th><th>State</th></tr></thead>
            <tbody>
            <tr><td>Print worker</td><td class="{{ ($report['workers']['print_worker']['state'] ?? '') === 'running' ? 'ok' : 'warn' }}">{{ $report['workers']['print_worker']['state'] ?? '—' }}</td></tr>
            <tr><td>Authority / heartbeat worker</td><td class="{{ ($report['workers']['authority_worker']['running'] ?? false) ? 'ok' : 'warn' }}">{{ ($report['workers']['authority_worker']['running'] ?? false) ? 'running' : 'not running' }}</td></tr>
            @foreach($report['workers']['web_backends'] ?? [] as $w)
                <tr><td>Web backend #{{ $w['worker'] }} ({{ $w['listen'] }})</td><td class="{{ $w['listening'] ? 'ok' : 'warn' }}">{{ $w['listening'] ? 'listening' : 'not listening' }}</td></tr>
            @endforeach
            <tr><td>TLS gateway :{{ $report['gateway']['https_port'] }}</td><td class="{{ $report['gateway']['https_listening'] ? 'ok' : 'warn' }}">{{ $report['gateway']['https_listening'] ? 'listening' : 'not listening' }} · certificate {{ $report['gateway']['certificate_present'] ? 'present' : 'missing' }}@if(isset($report['gateway']['certificate']['days_left'])) ({{ $report['gateway']['certificate']['days_left'] }} days left)@endif</td></tr>
            </tbody>
        </table>
    </section>

    <section class="card">
        <h2>Printing</h2>
        <p class="muted" style="margin:.2rem 0 .6rem">Network printers print directly from this Branch Server in Local Mode. USB printers need the Online POS.</p>
        <table>
            <thead><tr><th>Printer</th><th>Type</th><th>Role</th><th>Offline</th></tr></thead>
            <tbody>
            @forelse($report['print']['printers'] ?? [] as $p)
                <tr><td>{{ $p['name'] }}</td><td>{{ $p['type'] }}@if($p['ip']) <span class="muted">{{ $p['ip'] }}:{{ $p['port'] ?? 9100 }}</span>@endif</td><td>{{ $p['role'] }}</td><td class="{{ $p['edge_capable'] ? 'ok' : 'warn' }}">{{ $p['edge_capable'] ? 'yes' : 'Online only' }}</td></tr>
            @empty
                <tr><td colspan="4" class="muted">No printers configured for this branch.</td></tr>
            @endforelse
            </tbody>
        </table>
        @if(!empty($report['print']['jobs_by_status']))
            <p class="muted" style="margin:.6rem 0 0">Print jobs: @foreach($report['print']['jobs_by_status'] as $st => $n){{ $st }} {{ $n }}@if(!$loop->last) · @endif @endforeach</p>
        @endif
    </section>

    <section class="card">
        <h2>Backup &amp; recovery</h2>
        <dl>
            <dt>Recovery key</dt><dd class="{{ $report['backup']['recovery_key_configured'] ? 'ok' : 'bad' }}">{{ $report['backup']['recovery_key_configured'] ? 'configured (' . $report['backup']['recovery_key_id'] . ')' : 'missing' }}</dd>
            <dt>Last backup</dt><dd>{{ $report['backup']['last']['created_at'] ?? 'never' }}@if(isset($report['backup']['last']['age_seconds'])) <span class="muted">({{ (int) floor($report['backup']['last']['age_seconds'] / 60) }} min ago)</span>@endif</dd>
            <dt>Location</dt><dd class="muted">{{ $report['backup']['path'] }}</dd>
            <dt>Retention</dt><dd>{{ $report['backup']['retention'] }} copies</dd>
        </dl>
    </section>
</main>
{{-- 0.9.1 K8 — keeps the Switch to Offline status current while it runs (inline, no external file: works with NO Internet).
     Rendered ONLY while a switch is in progress: the idle page stays script-free. --}}
@if($swActive)
<script>
(function () {
    var box = document.getElementById('switch-status');
    if (!box || box.getAttribute('data-active') !== '1') { return; }
    var url = '{{ url('/edge/local/pos/authority/switch-status') }}';
    var healing = 'Branch Server theek ho raha hai… The switch continues by itself — nobody needs to press again.';
    var left = null;
    function el(id) { return document.getElementById(id); }
    function show(id, text) { var e = el(id); if (!e) { return; } e.textContent = text || ''; e.style.display = text ? '' : 'none'; }
    function mmss(s) { s = Math.max(0, s | 0); var m = Math.floor(s / 60), r = s % 60; return (m < 10 ? '0' : '') + m + ':' + (r < 10 ? '0' : '') + r; }
    function render(d) {
        var sw = d && d.switch ? d.switch : null;
        if (!sw) { show('switch-status-message', d && d.healing ? healing : ''); return; }
        box.style.display = '';
        box.className = sw.active ? 'warn' : (sw.status === 'done' ? 'ok' : 'bad');
        show('switch-status-message', sw.message || (d.healing ? healing : 'Switching to Offline…'));
        left = (typeof sw.remaining_seconds === 'number') ? sw.remaining_seconds : null;
        show('switch-status-countdown', left !== null ? 'Time left: ' + mmss(left) : '');
        show('switch-status-action', sw.action || '');
        show('switch-status-warnings', (sw.warnings || []).join(' '));
        if (!sw.active) { setTimeout(function () { window.location.reload(); }, 1500); return true; }
        return false;
    }
    function poll() {
        fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
            .then(function (r) { if (!r.ok) { throw new Error('status ' + r.status); } return r.json(); })
            .then(function (d) { if (!render(d)) { setTimeout(poll, 2000); } })
            .catch(function () { show('switch-status-message', healing); setTimeout(poll, 3000); });
    }
    setInterval(function () { if (left !== null && left > 0) { left -= 1; show('switch-status-countdown', 'Time left: ' + mmss(left)); } }, 1000);
    poll();
})();
</script>
@endif
</body>
</html>
