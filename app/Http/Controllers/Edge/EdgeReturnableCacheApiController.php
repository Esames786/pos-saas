<?php

namespace App\Http\Controllers\Edge;

use App\Http\Controllers\Controller;
use App\Models\Master\EdgeDevice;
use App\Models\Master\Tenant;
use App\Models\Tenant\Branch;
use App\Services\Edge\EdgeReturnableSaleProjectionService;
use App\Services\Tenancy\TenancyManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * OFFLINE EDGE — F1 (Cloud side): the branch's returnable-sale projection for the authenticated device (its own branch,
 * never another). Pulled by the appliance's standby worker when the advertised returnable watermark moved.
 * EDGE 0.9.1 (K4): optional body `since` = the cursor of the appliance's last package → only what changed (see
 * EdgeReturnableSaleProjectionService::packageSince).
 */
class EdgeReturnableCacheApiController extends Controller
{
    public function __construct(private readonly EdgeReturnableSaleProjectionService $projection, private readonly TenancyManager $tenancy)
    {
    }

    public function package(Request $request): JsonResponse
    {
        /** @var EdgeDevice $device */
        $device = $request->attributes->get('edgeDevice');
        $tenant = Tenant::find($device->tenant_id);
        if (! $tenant) {
            return response()->json(['status' => 'refused', 'failure_code' => 'WRONG_TENANT'], 403);
        }
        $this->tenancy->activate($tenant);
        try {
            $branch = Branch::on('tenant')->find((int) $device->branch_id);
            if (! $branch) {
                return response()->json(['status' => 'refused', 'failure_code' => 'BRANCH_UNKNOWN'], 409);
            }
            // EDGE 0.9.1 (K4): a request carrying `since` (any value, null included) speaks the delta protocol — the answer
            // adds mode / cursor / removed / population_count. Without the key: the 0.9.0 package, byte for byte.
            $since = $request->input('since');
            $package = $request->exists('since')
                ? $this->projection->packageSince($branch, is_string($since) ? $since : null)
                : $this->projection->package($branch);
        } finally {
            $this->tenancy->deactivate();
        }

        return response()->json(['status' => 'ok', 'package' => $package]);
    }
}
