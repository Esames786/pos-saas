<?php

namespace App\Services\Edge;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * OFFLINE EDGE — F1: pull the branch's returnable-sale projection from the Cloud (device-authenticated, TLS verified,
 * bounded timeouts). Standby only; never called synchronously after a WAN failure (the worker calls it on an
 * acknowledged heartbeat).
 *
 * EDGE 0.9.1 (K4): every pull sends `since` = the cursor of the last applied package (edge_local_meta.returnable_cache_cursor),
 * or null when there is none (first pull, a wiped mirror, an older Cloud that never issued one) — null asks for a FULL
 * package WITH a cursor. A 0.9.0 Cloud ignores the key and answers its full package (no `mode`), which the cache applies
 * as full. The cursor is opaque here: only the Cloud reads it.
 */
class EdgeReturnableCacheClient
{
    public function __construct(private readonly ?EdgeBranchContext $context = null)
    {
    }

    public function fetchPackage(): array
    {
        $url = (string) config('edge.standby.returnable_refresh_url', '');
        if ($url === '') {
            throw new RuntimeException('RETURNABLE_REFRESH_URL_MISSING: edge.standby.returnable_refresh_url is not configured.');
        }
        try {
            $response = Http::withHeaders([
                'X-Edge-Device-ID' => (string) config('edge.sync.device_id'),
                'Authorization' => 'Bearer ' . (string) config('edge.sync.device_secret'),
            ])
                ->withOptions(['verify' => true])
                ->connectTimeout((int) config('edge.sync.connect_timeout', 10))
                ->timeout(max((int) config('edge.sync.timeout', 20), 60))
                ->post($url, ['since' => $this->cursor()]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('RETURNABLE_REFRESH_UNREACHABLE: ' . $e->getMessage(), 0, $e);
        }
        $json = $response->json();
        if (! $response->ok() || ! is_array($json) || ($json['status'] ?? null) !== 'ok' || ! isset($json['package'])) {
            throw new RuntimeException('RETURNABLE_REFRESH_REFUSED: HTTP ' . $response->status() . ' ' . (string) ($json['failure_code'] ?? $json['message'] ?? ''));
        }

        return (array) $json['package'];
    }

    /**
     * The cursor to send, or null for a full package. A cursor is only trusted while the mirror it describes can still be
     * here: no mapping row AND no sale row at all (a wiped / rebuilt sales store under an old meta row) means "start over".
     * (A population made only of this appliance's own sales legitimately has no mapping row, but then its sales exist.)
     */
    public function cursor(): ?string
    {
        try {
            // 0.9.3: a sale this appliance could not store waits for a FULL package (a delta resends it only when it changes)
            if (app(EdgeReturnableSkipList::class)->fullPullDue()) {
                return null;
            }
            $meta = ($this->context ?? app(EdgeBranchContext::class))->current();
            $cursor = $meta?->getAttribute('returnable_cache_cursor');
            if (! is_string($cursor) || $cursor === '') {
                return null;
            }
            $conn = DB::connection('tenant');
            if (! $conn->table('edge_returnable_sales')->exists() && ! $conn->table('sales_orders')->exists()) {
                return null;
            }

            return $cursor;
        } catch (\Throwable) {
            return null; // an unreadable cursor costs one full package, never a failed refresh
        }
    }
}
