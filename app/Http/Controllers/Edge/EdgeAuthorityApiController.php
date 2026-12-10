<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\Master\EdgeDevice;
use App\Models\Master\Tenant;
use App\Services\Edge\EdgeAuthorityLeaseService;
use App\Services\Tenancy\TenancyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use RuntimeException;

/**
 * OFFLINE EDGE — P0 BRANCH AUTHORITY LEASE, the Cloud's device-authenticated endpoints.
 *
 * POST /api/edge/authority/heartbeat — the appliance renews the Cloud's lease for ITS branch (or asserts it took
 * over). POST /api/edge/authority/handback — the appliance returns authority when its sync is clean. Both are
 * scoped to the device's own branch (the middleware-authenticated active device is the only identity trusted).
 *
 * W-F VERSION REPORTING — a heartbeat may also carry an informational `build` block. It is validated on its own: an
 * invalid block is DROPPED (not recorded), never a reason to refuse the beat, so a malformed report can never cost the
 * branch its lease. It is recorded only after an ACCEPTED beat, outside the lease transaction, and only when it changed.
 *
 * EDGE 0.9.1 (K1) — a heartbeat may also carry a `health` block (the appliance's own database: ok / down / corrupt / healing).
 * Same rule as `build`: validated on its own, an invalid block is dropped, never a reason to refuse the beat. A valid one is
 * stored on the lease row inside the lease transaction. Every answer carries `detached` / `detached_at` / `detach_reason`;
 * a detached branch's `local_active` is refused with 409 EDGE_DETACHED (K2).
 */
class EdgeAuthorityApiController extends Controller
{
    public function __construct(private readonly TenancyManager $tenancy, private readonly EdgeAuthorityLeaseService $leases)
    {
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $data = $request->validate([
            'seq' => ['required', 'integer', 'min:1'],
            'edge_state' => ['required', 'string', 'in:standby,local_active,handing_back'],
        ]);
        /** @var EdgeDevice $device */
        $device = $request->attributes->get('edgeDevice');
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant) {
            return response()->json(['status' => 'refused', 'failure_code' => 'WRONG_TENANT'], 403);
        }
        // EDGE 0.9.1 (K1) — the optional health block, judged apart from the beat exactly like `build`: invalid → dropped.
        $health = $this->reportedHealth($request, $device);
        $this->tenancy->activate($tenant);
        try {
            $lease = $this->leases->heartbeat($device, (int) $data['seq'], (string) $data['edge_state'], $health);
            // Q — WARM STANDBY FRESHNESS: every accepted heartbeat tells the appliance where the Cloud stands
            // (config revision + official-stock watermark) so the standby can prove, and keep, its freshness.
            // W-F: it also carries the Cloud's capability advertisement (`capabilities`).
            $advertised = app(\App\Services\Edge\EdgeStandbyAdvertiser::class)->forDevice($device, $tenant);
        } catch (\App\Exceptions\EdgeStaleHeartbeatException $e) {
            // P5C — tell the appliance where the Cloud stands so it can resync its sequence (restore from an older backup,
            // a replacement machine) instead of missing forever.
            return response()->json(['status' => 'refused', 'failure_code' => $e->getMessage(), 'seq' => $e->cloudSeq], 409);
        } catch (\App\Exceptions\EdgeDetachedException $e) {
            // K2 — a detached Branch Server asserted local_active: refused, nothing written; it learns why.
            return response()->json(['status' => 'refused', 'failure_code' => $e->getMessage()] + $e->facts, 409);
        } catch (RuntimeException $e) {
            return response()->json(['status' => 'refused', 'failure_code' => $e->getMessage()], 409);
        } finally {
            $this->tenancy->deactivate();
        }

        // W-F — informational build report: after the lease work, master DB only, write-on-change, never fails the beat.
        $this->leases->recordBuildReport($device, $this->reportedBuild($request, $device));

        return response()->json(['status' => 'ok'] + $lease + $advertised);
    }

    /**
     * The heartbeat's `build` block when present AND valid; null otherwise (an old appliance sends none; an invalid block
     * is dropped and logged — the heartbeat itself is judged only on seq + edge_state).
     */
    private function reportedBuild(Request $request, EdgeDevice $device): ?array
    {
        try {
            $build = $request->input('build');
            if ($build === null) {
                return null;
            }
            $rules = ['build' => ['required', 'array']];
            foreach (EdgeAuthorityLeaseService::BUILD_STRING_FIELDS as $key => $max) {
                $rules["build.{$key}"] = ['nullable', 'string', "max:{$max}"];
            }
            foreach (EdgeAuthorityLeaseService::BUILD_LIST_FIELDS as $key => [$maxItems, $maxLen]) {
                $rules["build.{$key}"] = ['nullable', 'array', 'list', "max:{$maxItems}"];
                $rules["build.{$key}.*"] = ['string', "max:{$maxLen}"];
            }
            $validator = Validator::make(['build' => $build], $rules);
            if ($validator->fails()) {
                Log::notice('[edge-authority] heartbeat build block ignored (invalid)', [
                    'device' => (string) $device->public_uuid, 'errors' => array_slice($validator->errors()->keys(), 0, 10),
                ]);

                return null;
            }

            return is_array($build) ? $build : null;
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * EDGE 0.9.1 (K1) — the heartbeat's `health` block when present AND valid, normalized for the lease row; null otherwise
     * (a 0.9.0 appliance sends none; an invalid block is dropped and logged — it never refuses the beat).
     *   health: {db: ok|down|corrupt|healing, can_take_over: bool, reason: ?string ≤190, since: ?ISO-8601,
     *            heal: ?{phase, last_result, last_heal_at}}
     *
     * @return array{edge_health:string, edge_health_reason:?string}|null
     */
    private function reportedHealth(Request $request, EdgeDevice $device): ?array
    {
        try {
            $health = $request->input('health');
            if ($health === null) {
                return null;
            }
            $validator = Validator::make(['health' => $health], [
                'health' => ['required', 'array'],
                'health.db' => ['required', 'string', 'in:' . implode(',', array_keys(EdgeAuthorityLeaseService::HEALTH_DB_MAP))],
                'health.can_take_over' => ['nullable', 'boolean'],
                'health.reason' => ['nullable', 'string', 'max:' . EdgeAuthorityLeaseService::HEALTH_REASON_MAX],
                'health.since' => ['nullable', 'string', 'max:64', 'date'],
                'health.heal' => ['nullable', 'array'],
                'health.heal.phase' => ['nullable', 'string', 'max:40'],
                'health.heal.last_result' => ['nullable', 'string', 'max:190'],
                'health.heal.last_heal_at' => ['nullable', 'string', 'max:64', 'date'],
            ]);
            if ($validator->fails()) {
                Log::notice('[edge-authority] heartbeat health block ignored (invalid)', [
                    'device' => (string) $device->public_uuid, 'errors' => array_slice($validator->errors()->keys(), 0, 10),
                ]);

                return null;
            }

            return EdgeAuthorityLeaseService::normalizeHealth($health);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function handback(Request $request): JsonResponse
    {
        $data = $request->validate([
            'outbox_pending' => ['required', 'integer', 'min:0'],
            'failed_permanent' => ['required', 'integer', 'min:0'],
        ]);
        /** @var EdgeDevice $device */
        $device = $request->attributes->get('edgeDevice');
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant) {
            return response()->json(['status' => 'refused', 'failure_code' => 'WRONG_TENANT'], 403);
        }
        $this->tenancy->activate($tenant);
        try {
            $lease = $this->leases->handback($device, (int) $data['outbox_pending'], (int) $data['failed_permanent']);
        } catch (RuntimeException $e) {
            return response()->json(['status' => 'refused', 'failure_code' => $e->getMessage()], 422);
        } finally {
            $this->tenancy->deactivate();
        }

        return response()->json(['status' => 'ok'] + $lease);
    }
}
