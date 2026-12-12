<?php

namespace App\Http\Middleware;

use App\Models\Edge\EdgeLocalUserCredential;
use App\Models\Tenant\User;
use App\Services\Edge\EdgeBranchContext;
use App\Services\Edge\SelfHeal\EdgeLocalRepairNotice;
use App\Support\EdgeRuntime;
use App\Support\EdgeUserAuthz;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * EDGE-LOCAL-AUTH-1 / EDGE-LOCAL-POS-1 (slice 1.1) — guard for Branch Server routes that require a
 * CURRENT local session. Only exists on a branch_server; redirects an unauthenticated request to the
 * local login. Uses the same `tenant` session guard the rest of the app uses.
 *
 * SESSION FRESHNESS (slice 1.1): `auth('tenant')->check()` alone is not enough for operational
 * mutations — a cashier may have been disabled, made Edge-ineligible, removed from the bound branch,
 * had their local credential disabled, or belong to a superseded activation epoch while an old session
 * still exists. Every protected request therefore re-establishes a CURRENT principal: bound appliance,
 * fresh active + Edge-eligible + branch-authorized user, and an ACTIVE local credential matching the
 * bound branch + current activation_epoch. A stale session is logged out and fails closed. (This does
 * NOT re-verify the password — the credential VERIFIER runs only at login; this is row-state freshness.)
 */
class EnsureEdgeAuthenticated
{
    public function __construct(private readonly EdgeBranchContext $context)
    {
    }

    public function handle(Request $request, Closure $next)
    {
        if (! EdgeRuntime::isBranchServer()) {
            throw new NotFoundHttpException();
        }
        // 0.9.1 self-heal: while the local database is being rebuilt, the plain "repairing itself" notice from the state file -
        // before any query (the session is kept: nobody is logged out by a repair). A database that is simply down is answered
        // the same way by the exception renderer (bootstrap/app.php).
        $repair = EdgeLocalRepairNotice::fromStateFile();
        if ($repair->healRunning()) {
            // 0.9.3: Switch to Offline pressed now is KEPT (state file) and done by itself after the repair — the session's user id
            // is read from the session store (no database); who may switch is checked when the database answers again.
            if ($request->isMethod('POST') && $request->is('edge/local/pos/authority/switch-offline') && (string) $request->input('confirm') === 'yes') {
                $guard = auth('tenant');
                $userId = $guard instanceof \Illuminate\Auth\SessionGuard ? (int) $request->session()->get($guard->getName(), 0) : 0;
                if (\App\Services\Edge\EdgeOfflineSwitchService::noteDuringRepair($userId)) {
                    $repair = EdgeLocalRepairNotice::fromStateFile();
                }
            }

            return $repair->toResponse($request);
        }
        if (! auth('tenant')->check()) {
            return $this->refuse($request);
        }

        // ── freshness: the session must map to a CURRENTLY valid local principal ──
        $meta = $this->context->tryCurrent();
        $user = User::on('tenant')->find((int) auth('tenant')->id()); // fresh row, never the cached session model
        $fresh = false;
        if ($meta !== null && $user !== null
            && EdgeUserAuthz::isActive($user)
            && EdgeUserAuthz::isEdgeLoginEligible($user)
            && EdgeUserAuthz::mayOperateBranch($user, (int) $meta->branch_id)) {
            $cred = EdgeLocalUserCredential::where('user_id', $user->id)->first();
            $fresh = $cred !== null
                && $cred->isActive()
                && (int) $cred->branch_id === (int) $meta->branch_id
                && (int) $cred->activation_epoch === (int) $meta->activation_epoch;
        }

        if (! $fresh) {
            // stale local session — invalidate it and fail closed.
            auth('tenant')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return $this->refuse($request);
        }

        return $next($request);
    }

    private function refuse(Request $request)
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        return redirect('/edge/local/login');
    }
}
