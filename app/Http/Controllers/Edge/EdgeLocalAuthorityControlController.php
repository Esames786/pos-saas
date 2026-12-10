<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Services\Edge\EdgeAuthorityService;
use App\Services\Edge\EdgeHandbackOrchestrator;
use App\Services\Edge\EdgeOfflineSwitchService;
use App\Services\Edge\SelfHeal\EdgeLocalRepairNotice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * OWNER CONTROL (21 Nov 2026) — the two supervised authority actions as buttons on the EXISTING operator status page
 * (`edge.health`, /edge/local/pos/health):
 *
 *   Switch to Offline  → 0.9.1 K8: EdgeOfflineSwitchService::request(by) — RECORDS the switch in state/authority.json and returns
 *                        at once; the authority worker completes it (cooperative hand-over while the Cloud answers, otherwise a
 *                        countdown to the lease lapse, after a self-heal when the local DB is unhealthy). The page polls
 *                        switchStatus() and shows switching / countdown mm:ss / "Branch Server theek ho raha hai…" / done / the ONE
 *                        remaining human action. A person presses ONCE; nobody presses again.
 *   Return to Online   → EdgeHandbackOrchestrator::run(by) (the same orchestrated handback the CLI uses); while a switch is still
 *                        pending (not committed) it withdraws that switch instead.
 *
 * The safe-moment rule is never bypassed (the worker commits only at the Cloud's cooperative holder=edge acknowledgement or at the
 * lapse on this clock); standby freshness is a recorded warning on the switch (W5). There is NO stale override on this surface
 * (the CLI keeps `--accept-stale --reason`), NO automatic failover (auto-takeover stays a separate, default-OFF setting), and NO
 * Artisan execution over HTTP.
 *
 * Guards: edge.auth + edge.branch (enrolled local session on the bound branch) → explicit action permission
 * (PERMISSION, replicated from the Cloud role grants) → CSRF (web group) → explicit `confirm=yes` field (the page asks in the
 * browser first) → one appliance-wide lock (concurrent clicks: the second is told to wait) → idempotent (already Offline /
 * already switching / already Online returns a notice, not a second transition) → audited (user id, employee code, IP, action,
 * outcome, switch id).
 */
class EdgeLocalAuthorityControlController extends Controller
{
    /** The explicit action permission: who may manage Offline Edge security on the Cloud may switch the branch here. */
    public const PERMISSION = 'tenant.offline-edge.security';

    public const LOCK = 'edge-local-authority-control';

    public const ACTION_SWITCH_OFFLINE = 'switch_offline';

    public const ACTION_RETURN_ONLINE = 'return_online';

    public function __construct(
        private readonly EdgeAuthorityService $authority,
        private readonly EdgeHandbackOrchestrator $handback,
        private readonly EdgeOfflineSwitchService $switch,
    ) {
    }

    public function switchOffline(Request $request): RedirectResponse|JsonResponse|Response
    {
        return $this->act($request, self::ACTION_SWITCH_OFFLINE);
    }

    public function returnOnline(Request $request): RedirectResponse|JsonResponse|Response
    {
        return $this->act($request, self::ACTION_RETURN_ONLINE);
    }

    /**
     * 0.9.1 K8 — the live status of a Switch to Offline (polled by the status page every few seconds). Non-secret: state, phase,
     * message, countdown, the one human action, warnings, DB health class. Never cached.
     */
    public function switchStatus(): JsonResponse
    {
        try {
            $status = $this->switch->status();
        } catch (Throwable $e) {
            $status = ['state' => null, 'switch' => null, 'healing' => true, 'error' => 'status unavailable',
                'message' => EdgeOfflineSwitchService::MESSAGE_HEALING, 'generated_at' => now()->toIso8601String()];
        }

        return response()->json($status)->header('Cache-Control', 'no-store, max-age=0');
    }

    private function act(Request $request, string $action): RedirectResponse|JsonResponse|Response
    {
        $user = auth('tenant')->user();
        abort_unless($user !== null && $user->can(self::PERMISSION), 403,
            'Switching this branch between Online and Offline needs the Offline Edge security permission (' . self::PERMISSION . ').');

        // Identity for the audit trail comes from the authenticated session, never from the form.
        $by = trim((string) $user->name) . ' (' . trim((string) ($user->employee_code ?? '')) . ')';

        if ((string) $request->input('confirm') !== 'yes') {
            return $this->finish($request, $action, $user, false, 'Not confirmed — the action was not performed.', 'not_confirmed');
        }

        $lock = Cache::lock(self::LOCK, 120);
        if (! $lock->get()) {
            return $this->finish($request, $action, $user, false, 'Another authority change is already in progress — wait a moment and refresh.', 'busy');
        }

        try {
            if ($action === self::ACTION_SWITCH_OFFLINE) {
                if ($this->authority->state() === EdgeAuthorityService::LOCAL_ACTIVE) {
                    return $this->finish($request, $action, $user, true, 'This Branch Server is already OFFLINE (Local Mode active) — nothing changed.', 'already');
                }
                // K8: record the request and return at once — the authority worker completes it (and the page shows how).
                $r = $this->switch->request($by, $user->id !== null ? (int) $user->id : null);

                return $this->finish($request, $action, $user, (bool) $r['ok'], (string) $r['message'], (string) $r['outcome'], $r['switch']['id'] ?? null);
            }

            $state = $this->authority->state();
            if (! in_array($state, [EdgeAuthorityService::LOCAL_ACTIVE, EdgeAuthorityService::HANDING_BACK], true)) {
                // Still standby: a Switch to Offline that has not committed yet is withdrawn (the Cloud keeps selling).
                $c = $this->switch->cancel($by);
                if ($c['outcome'] === 'cancelled' || $c['outcome'] === 'completing') {
                    return $this->finish($request, $action, $user, (bool) $c['ok'], (string) $c['message'], 'switch_' . $c['outcome']);
                }

                return $this->finish($request, $action, $user, true, 'The Cloud already sells for this branch (ONLINE) — nothing to return.', 'already');
            }
            // The orchestrated handback: assesses connectivity, Cloud fence, sync cleanliness, reservations; fences the
            // appliance; asks the Cloud; never discards anything. Blockers come back named.
            $r = $this->handback->run($by);
            $blockers = (array) ($r['blockers'] ?? []);
            if ($blockers !== []) {
                $text = implode('; ', array_map(
                    fn ($b) => is_array($b) ? trim((string) ($b['code'] ?? '') . ' — ' . (string) ($b['detail'] ?? ''), ' —') : (string) $b,
                    $blockers
                ));

                return $this->finish($request, $action, $user, false, 'Return to Online is BLOCKED: ' . $text, 'blocked');
            }
            if (! empty($r['error'])) {
                return $this->finish($request, $action, $user, false, 'Return to Online failed: ' . (string) $r['error'] . ' (authority ' . (string) ($r['authority_state'] ?? '?') . ' — still fenced; fix the cause and press again).', 'error');
            }

            return $this->finish($request, $action, $user, true, 'ONLINE — authority handed back to the Cloud. Cashiers go back to the BINGOO Online POS and open a new shift there.', 'ok');
        } catch (RuntimeException $e) {
            // 0.9.1 self-heal: a QueryException IS a RuntimeException - a database that went down (or is being rebuilt) is the
            // plain repair notice, never "refused: SQLSTATE[...]". A switch recorded before is kept and finishes after the heal.
            $repair = EdgeLocalRepairNotice::fromStateFile();
            if ($repair->covers($e)) {
                return $repair->toResponse($request);
            }
            // The engine's own refusal, verbatim (e.g. "Handback refused — sync is not clean (pending 3, needs attention 0)").
            return $this->finish($request, $action, $user, false, ($action === self::ACTION_SWITCH_OFFLINE ? 'Switch to Offline refused: ' : 'Return to Online refused: ') . $e->getMessage(), 'refused');
        } finally {
            $lock->release();
        }
    }

    private function finish(Request $request, string $action, $user, bool $ok, string $message, string $outcome, ?string $switchId = null): RedirectResponse|JsonResponse
    {
        Log::info('[edge-authority-control]', [
            'action' => $action,
            'outcome' => $outcome,
            'ok' => $ok,
            'user_id' => $user->id,
            'employee_code' => $user->employee_code ?? null,
            'ip' => $request->ip(),
            'message' => $message,
            'switch_id' => $switchId,
        ]);

        $payload = [
            'ok' => $ok,
            'action' => $action,
            'outcome' => $outcome,
            'message' => $message,
            'switch_id' => $switchId,
            'at' => now()->toIso8601String(),
        ];
        if ($request->expectsJson()) {
            return response()->json($payload, $ok ? 200 : 422);
        }

        return redirect()->to('/edge/local/pos/health')->with('authority_control', $payload);
    }
}
