<?php

namespace App\Services\Edge;

use App\Models\Tenant\Branch;
use App\Models\Tenant\SalesOrder;
use App\Support\Pos\RecentOrders;
use Illuminate\Support\Facades\DB;

/**
 * OFFLINE EDGE — F1 (Cloud side): the SALE PROJECTION a branch appliance mirrors while the Cloud writes.
 *
 * Read-only, from the Cloud's own truth. The population is the UNION of two rules, each the appliance needs for one job:
 *
 *   RETURNABLE  the branch's sales still returnable (status paid / partially_returned) within the configured window —
 *               with the lines (all kinds — combo components restore stock in proportion), the tenders (default refund
 *               method policy), the posted returns (exact remaining discount/tax allocation) and the unit facts
 *               (unit-aware return stepper). What the RETURN flow may touch is still exactly RETURNABLE_STATUSES: the
 *               appliance keeps the Cloud status per mirrored sale and its return guard filters on it.
 *   RECENT      Phase 4 gap C (owner decision 18 Oct 2026): the sales Online's Recent Orders list shows — every non-held
 *               sale with a sale number, cancelled INCLUDED — newest `edge.returns.recent_orders_mirror_limit` (200) by
 *               id, a superset of any Online list of 50 after the operator's order-type / data-scope narrowing. Each
 *               carries what the shared view's row needs: restaurant_table_id (the label is the bootstrapped table row's
 *               table_no, resolved by identity on the appliance exactly as Online resolves it through the relation),
 *               restaurant_waiter_id, delivery_channel_id, delivery_rider_id, customer name/phone, vehicle, payment_status.
 *
 * The WATERMARK is a content hash over everything that can change a returnable balance OR a Recent Orders row (status,
 * updated_at, grand_total, table), advertised on every heartbeat so the appliance can prove its cache is current and
 * re-pull when a mirrored sale changes (cancelled after mirroring, table moved, partially returned).
 *
 * EDGE 0.9.1 (contract K4) — `returnable/refresh?since`. The 0.9.0 package rewrote ~12 MB on the appliance on almost every
 * trading tick. A request that carries the `since` key (any value) gets the same package shape plus:
 *   mode              'full' (every population sale) or 'delta' (only the population sales that changed since the cursor)
 *   cursor            opaque, signed: the population as {cloud sale id => 4-byte fingerprint of that sale's watermark parts};
 *                     NULL when the population is too large to carry one (the appliance then keeps pulling full packages)
 *   removed           delta only: the cloud sale ids that were in the cursor's population and are not any more (left the
 *                     14-day window / the newest-200 set, or were deleted) — the appliance prunes them
 *   population_count  how many sales the population holds now
 * The fingerprint uses EXACTLY the parts the watermark hashes, so "the watermark moved" and "some sale's fingerprint
 * moved" are the same event: a new sale, an edited / voided sale, a new return on an old sale all show up, whether or
 * not the writer touched updated_at. A missing, unreadable, foreign, out-of-generation or stale (older full than
 * edge.returns.delta_full_refresh_hours) cursor gets a FULL package. A request WITHOUT the key (a 0.9.0 appliance) gets
 * today's package, byte for byte.
 */
class EdgeReturnableSaleProjectionService
{
    public const RETURNABLE_STATUSES = EdgeReturnableSaleCacheService::RETURNABLE_STATUSES;

    /** Additive package generation: 2 = recent-orders population + presentation fields (18 Oct 2026). */
    public const PACKAGE_GENERATION = 2;

    /** The appliance owns the mode names (this Cloud-only class is not in the Branch Server package). */
    public const MODE_FULL = EdgeReturnableSaleCacheService::MODE_FULL;
    public const MODE_DELTA = EdgeReturnableSaleCacheService::MODE_DELTA;

    /** Cursor wire format version (prefix of the opaque string). */
    private const CURSOR_PREFIX = 'rc1';

    /** Bytes of the per-sale fingerprint inside a cursor. */
    private const FINGERPRINT_BYTES = 4;

    /** A `since` longer than this is not a cursor this Cloud issued (the population cap keeps real ones far below). */
    private const CURSOR_MAX_LENGTH = 2_000_000;

    private function windowStart(): string
    {
        $days = max(1, (int) config('edge.returns.cache_window_days', 14));

        return now()->subDays($days)->toDateString();
    }

    private function recentLimit(): int
    {
        return max(RecentOrders::LIMIT, (int) config('edge.returns.recent_orders_mirror_limit', 200));
    }

    /** @return int[] ascending ids: returnable-in-window ∪ Online's recent-orders population (newest N non-held, numbered). */
    private function populationIds(int $branchId): array
    {
        $conn = DB::connection('tenant');
        $returnable = $conn->table('sales_orders')
            ->where('branch_id', $branchId)
            ->whereIn('status', self::RETURNABLE_STATUSES)
            ->whereRaw('COALESCE(business_date, DATE(sale_date)) >= ?', [$this->windowStart()])
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        $recent = $conn->table('sales_orders')
            ->where('branch_id', $branchId)
            ->whereNotIn('status', RecentOrders::EXCLUDED_STATUSES)
            ->whereNotNull('sale_no')
            ->orderByDesc('id')->limit($this->recentLimit())
            ->pluck('id')->map(fn ($v) => (int) $v)->all();
        $ids = array_values(array_unique(array_merge($returnable, $recent)));
        sort($ids);

        return $this->withoutUnheldReferences($branchId, $ids);
    }

    /**
     * EDGE-DEALS-MENU-COPY-1 (11 Dec 2026) — the projection never names what the appliance cannot hold. The appliance applies
     * a package in ONE transaction with foreign keys ON (EdgeReturnableSaleCacheService::apply): a single line pointing at a
     * product / variant / deal outside its menu copy failed the whole package, every tick, forever (a live branch: 260 of
     * 6,623 bills carried deals the copy did not ship; ~12 MB re-pulled every 20 s and nothing ever saved).
     *
     * A sale is left out of the population — so out of the watermark, the cursor fingerprints and the package alike — when
     * any of its lines, or any line of its returns, names a product, variant or deal outside
     * EdgeBootstrapService::deliveredProductIdentities (the very ids the menu copy ships), or no product at all. Tenders
     * need no rule here: the appliance skips a tender whose method it does not hold. A sale left out is still returnable
     * Online; it enters the population by itself (a new id for the cursor) once the menu copy holds what it names.
     *
     * @param  int[]  $ids  ascending
     * @return int[]  ascending
     */
    private function withoutUnheldReferences(int $branchId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $branch = Branch::on('tenant')->find($branchId);
        if (! $branch) {
            return [];
        }
        $held = app(EdgeBootstrapService::class)->deliveredProductIdentities($branch);
        $products = array_map('intval', array_keys($held['products']));
        $variants = array_map('intval', array_keys($held['variants']));
        $combos = array_map('intval', array_keys($held['combos'] ?? []));
        $conn = DB::connection('tenant');
        $unheld = function ($q, string $prefix, bool $withCombo) use ($products, $variants, $combos): void {
            $q->where(function ($w) use ($prefix, $products, $variants, $combos, $withCombo) {
                $w->whereNull($prefix . 'product_id')
                    ->orWhereNotIn($prefix . 'product_id', $products ?: [0])
                    ->orWhere(fn ($v) => $v->whereNotNull($prefix . 'product_variant_id')->whereNotIn($prefix . 'product_variant_id', $variants ?: [0]));
                if ($withCombo) {
                    $w->orWhere(fn ($c) => $c->whereNotNull($prefix . 'combo_id')->whereNotIn($prefix . 'combo_id', $combos ?: [0]));
                }
            });
        };
        $out = [];
        foreach (array_chunk($ids, 1000) as $chunk) {
            $lineQ = $conn->table('sales_order_lines')->whereIn('sales_order_id', $chunk);
            $unheld($lineQ, '', true);
            $returnQ = $conn->table('sales_return_lines as rl')->join('sales_returns as r', 'r.id', '=', 'rl.sales_return_id')
                ->whereIn('r.sales_order_id', $chunk);
            $unheld($returnQ, 'rl.', false);
            foreach ($lineQ->distinct()->pluck('sales_order_id')->concat($returnQ->distinct()->pluck('r.sales_order_id')) as $id) {
                $out[(int) $id] = true;
            }
        }

        return $out === [] ? $ids : array_values(array_filter($ids, fn (int $id) => ! isset($out[$id])));
    }

    /**
     * One read of everything the watermark hashes, kept both FLAT (the watermark, unchanged since 0.9.0) and PER SALE (the
     * K4 fingerprints).
     *
     * @return array{watermark:string, fingerprints:array<int,string>}  fingerprints: cloud sale id => raw bytes, ascending ids
     */
    private function snapshot(int $branchId): array
    {
        $conn = DB::connection('tenant');
        $ids = $this->populationIds($branchId);
        $parts = [];
        $perSale = [];
        if ($ids !== []) {
            foreach ($conn->table('sales_orders')->whereIn('id', $ids)->orderBy('id')->get(['id', 'status', 'updated_at', 'grand_total', 'restaurant_table_id']) as $s) {
                $part = 's:' . $s->id . ':' . $s->status . ':' . $s->updated_at . ':' . $s->grand_total . ':' . ($s->restaurant_table_id ?? '');
                $parts[] = $part;
                $perSale[(int) $s->id] = [$part];
            }
            foreach ($conn->table('sales_order_lines')->whereIn('sales_order_id', $ids)->orderBy('id')->get(['id', 'sales_order_id', 'quantity', 'returned_quantity']) as $l) {
                $part = 'l:' . $l->id . ':' . $l->quantity . ':' . $l->returned_quantity;
                $parts[] = $part;
                if (isset($perSale[(int) $l->sales_order_id])) {
                    $perSale[(int) $l->sales_order_id][] = $part;
                }
            }
            foreach ($conn->table('sales_returns')->whereIn('sales_order_id', $ids)->orderBy('id')->get(['id', 'sales_order_id', 'status', 'grand_total', 'updated_at']) as $r) {
                $part = 'r:' . $r->id . ':' . $r->status . ':' . $r->grand_total . ':' . $r->updated_at;
                $parts[] = $part;
                if (isset($perSale[(int) $r->sales_order_id])) {
                    $perSale[(int) $r->sales_order_id][] = $part;
                }
            }
        }
        ksort($perSale);
        $fingerprints = [];
        foreach ($perSale as $id => $saleParts) {
            $fingerprints[$id] = substr(hash('sha256', implode('|', $saleParts), true), 0, self::FINGERPRINT_BYTES);
        }

        return [
            'watermark' => 'rw:' . substr(hash('sha256', implode('|', $parts) . '|' . $branchId . '|g' . self::PACKAGE_GENERATION), 0, 40),
            'fingerprints' => $fingerprints,
        ];
    }

    /** @return array{watermark:string, as_of:string} */
    public function watermark(int $branchId): array
    {
        $watermark = $this->snapshot($branchId)['watermark'];

        return ['watermark' => $watermark, 'as_of' => now()->toIso8601String()];
    }

    /** The 0.9.0 package (a request without `since`): unchanged, byte for byte. */
    public function package(Branch $branch): array
    {
        $branchId = (int) $branch->id;
        $wm = $this->watermark($branchId);
        $ids = $this->populationIds($branchId);

        return [
            'branch_id' => $branchId,
            'watermark' => $wm['watermark'],
            'as_of' => $wm['as_of'],
            'generation' => self::PACKAGE_GENERATION,
            'window_days' => (int) config('edge.returns.cache_window_days', 14),
            'recent_limit' => $this->recentLimit(),
            'sales' => $this->projectSales($ids),
        ];
    }

    /**
     * K4 — the package for a request that carries `since` (null / empty / unknown = no usable cursor → FULL).
     * The fingerprints are read BEFORE the sales are projected: a sale that changes in between is sent in its newer form
     * and, its fingerprint in the new cursor being the older one, sent again on the next pull (never missed).
     */
    public function packageSince(Branch $branch, ?string $since): array
    {
        $branchId = (int) $branch->id;
        $snap = $this->snapshot($branchId);
        $asOf = now()->toIso8601String();
        $current = $snap['fingerprints'];

        $previous = $this->decodeCursor($since, $branchId);
        $fullEvery = max(1, (int) config('edge.returns.delta_full_refresh_hours', 6)) * 3600;
        if ($previous !== null && (now()->getTimestamp() - $previous['full_at']) >= $fullEvery) {
            $previous = null; // the periodic safety net: a full package now and then (unchanged rows are not rewritten)
        }

        if ($previous === null) {
            $mode = self::MODE_FULL;
            $sendIds = array_keys($current);
            $removed = [];
            $fullAt = now()->getTimestamp();
        } else {
            $mode = self::MODE_DELTA;
            $sendIds = [];
            foreach ($current as $id => $fp) {
                if (! isset($previous['fingerprints'][$id]) || ! hash_equals($previous['fingerprints'][$id], $fp)) {
                    $sendIds[] = $id;
                }
            }
            $removed = array_values(array_map('intval', array_keys(array_diff_key($previous['fingerprints'], $current))));
            $fullAt = $previous['full_at'];
        }

        $cursor = count($current) <= max(0, (int) config('edge.returns.delta_max_population', 20000))
            ? $this->encodeCursor($branchId, $fullAt, $current)
            : null;

        return [
            'branch_id' => $branchId,
            'watermark' => $snap['watermark'],
            'as_of' => $asOf,
            'generation' => self::PACKAGE_GENERATION,
            'window_days' => (int) config('edge.returns.cache_window_days', 14),
            'recent_limit' => $this->recentLimit(),
            'sales' => $this->projectSales($sendIds),
            'mode' => $mode,
            'cursor' => $cursor,
            'removed' => $removed,
            'population_count' => count($current),
        ];
    }

    /** @param int[] $ids */
    private function projectSales(array $ids): array
    {
        $sales = [];
        if ($ids === []) {
            return $sales;
        }
        $orders = SalesOrder::on('tenant')->whereIn('id', $ids)->with(['lines.product.unit', 'payments.method', 'returns.lines'])->orderBy('id')->get();
        foreach ($orders as $o) {
            $sales[] = [
                'cloud_sales_order_id' => (int) $o->id,
                'sale_uuid' => $o->sale_uuid ?: null,
                'sale_no' => (string) $o->sale_no,
                'status' => (string) $o->status,
                'returnable' => in_array((string) $o->status, self::RETURNABLE_STATUSES, true),
                'payment_status' => $o->payment_status !== null ? (string) $o->payment_status : null,
                'updated_at' => optional($o->updated_at)->toIso8601String(),
                'order_type' => (string) $o->order_type,
                'sale_date' => optional($o->sale_date)->toIso8601String() ?? (string) $o->sale_date,
                'business_date' => $o->business_date ? \Illuminate\Support\Carbon::parse($o->business_date)->toDateString() : null,
                'completed_at' => optional($o->completed_at)->toIso8601String(),
                'terminal_id' => $o->terminal_id ? (int) $o->terminal_id : null,
                'customer_id' => $o->customer_id ? (int) $o->customer_id : null,
                'customer_name' => $o->customer_name,
                'customer_phone' => $o->customer_phone,
                'restaurant_waiter_id' => $o->restaurant_waiter_id ? (int) $o->restaurant_waiter_id : null,
                // Gap C — the Recent Orders row: table (label = the bootstrapped table row's table_no), channel, rider.
                'restaurant_table_id' => $o->restaurant_table_id ? (int) $o->restaurant_table_id : null,
                'delivery_channel_id' => $o->delivery_channel_id ? (int) $o->delivery_channel_id : null,
                'delivery_rider_id' => $o->delivery_rider_id ? (int) $o->delivery_rider_id : null,
                'vehicle_number' => $o->vehicle_number,
                'created_by_user_id' => $o->created_by_user_id ? (int) $o->created_by_user_id : null,
                'subtotal' => (float) $o->subtotal, 'discount_type' => (string) ($o->discount_type ?? 'none'), 'discount_value' => (float) ($o->discount_value ?? 0),
                'discount_amount' => (float) $o->discount_amount, 'promo_code' => $o->promo_code, 'tax_amount' => (float) $o->tax_amount,
                'service_charge_amount' => (float) ($o->service_charge_amount ?? 0), 'delivery_charge_amount' => (float) ($o->delivery_charge_amount ?? 0),
                'tip_amount' => (float) ($o->tip_amount ?? 0), 'grand_total' => (float) $o->grand_total, 'paid_amount' => (float) ($o->paid_amount ?? $o->grand_total),
                'change_amount' => (float) ($o->change_amount ?? 0),
                'lines' => $o->lines->map(fn ($l) => [
                    'cloud_line_id' => (int) $l->id,
                    'line_uuid' => $l->line_uuid ?: null,
                    'parent_cloud_line_id' => $l->parent_sales_order_line_id ? (int) $l->parent_sales_order_line_id : null,
                    'line_kind' => (string) ($l->line_kind ?? 'standard'),
                    'combo_id' => $l->combo_id ? (int) $l->combo_id : null,
                    'product_id' => (int) $l->product_id,
                    'product_variant_id' => $l->product_variant_id ? (int) $l->product_variant_id : null,
                    'product_name' => (string) $l->product_name,
                    'quantity' => (float) $l->quantity,
                    'returned_quantity' => (float) $l->returned_quantity,
                    'unit_code' => $l->unit_code ?: ($l->product?->unit?->code),
                    'unit_type' => $l->product?->unit?->unit_type ?? 'quantity',
                    'unit_price' => (float) $l->unit_price,
                    'unit_cost' => (float) ($l->unit_cost ?? 0),
                    'discount_amount' => (float) ($l->discount_amount ?? 0),
                    'tax_amount' => (float) ($l->tax_amount ?? 0),
                    'line_total' => (float) $l->line_total,
                ])->values()->all(),
                'payments' => $o->payments->map(fn ($p) => [
                    'payment_method_id' => (int) $p->payment_method_id, 'method_type' => (string) ($p->method?->method_type ?? ''),
                    'amount' => (float) $p->amount, 'tendered_amount' => $p->tendered_amount !== null ? (float) $p->tendered_amount : null,
                    'change_amount' => (float) ($p->change_amount ?? 0), 'transaction_ref' => $p->transaction_ref,
                ])->values()->all(),
                'returns' => $o->returns->where('status', 'posted')->map(fn ($r) => [
                    'cloud_return_id' => (int) $r->id, 'return_no' => (string) $r->return_no,
                    'return_date' => optional($r->return_date)->toIso8601String(), 'business_date' => $r->business_date ? \Illuminate\Support\Carbon::parse($r->business_date)->toDateString() : null,
                    'subtotal' => (float) $r->subtotal, 'discount_amount' => (float) ($r->discount_amount ?? 0), 'tax_amount' => (float) $r->tax_amount,
                    'delivery_charge_amount' => (float) ($r->delivery_charge_amount ?? 0), 'grand_total' => (float) $r->grand_total,
                    'refund_method' => $r->refund_method, 'refund_amount' => (float) $r->refund_amount,
                    'lines' => $r->lines->map(fn ($rl) => [
                        'cloud_line_id' => (int) $rl->sales_order_line_id, 'product_id' => (int) $rl->product_id, 'product_variant_id' => $rl->product_variant_id ? (int) $rl->product_variant_id : null,
                        'quantity' => (float) $rl->quantity, 'unit_price' => (float) $rl->unit_price, 'discount_amount' => (float) ($rl->discount_amount ?? 0),
                        'tax_amount' => (float) $rl->tax_amount, 'line_total' => (float) $rl->line_total,
                    ])->values()->all(),
                ])->values()->all(),
            ];
        }

        return $sales;
    }

    /* ── the K4 cursor: rc1.<base64url body>.<base64url mac> ─────────────────────────────────────────────────────────── */

    /**
     * body = header (branch, generation, window days, recent limit, last-full time, issue time, count) + per sale
     * (LEB128 id gap, 4-byte fingerprint), ascending ids; mac = first 16 bytes of HMAC-SHA256 under a key derived from
     * the app key. About 6 bytes per sale: a busy branch's ~5,000-sale population is ~40 KB, against ~12 MB for a full package.
     *
     * @param  array<int,string>  $fingerprints  ascending cloud sale ids
     */
    private function encodeCursor(int $branchId, int $fullAt, array $fingerprints): string
    {
        $body = pack('NnnnNNN', $branchId, self::PACKAGE_GENERATION, $this->cursorWindowDays(), $this->cursorRecentLimit(), $fullAt, now()->getTimestamp(), count($fingerprints));
        $previous = 0;
        foreach ($fingerprints as $id => $fp) {
            $body .= self::varint((int) $id - $previous) . $fp;
            $previous = (int) $id;
        }
        $mac = substr(hash_hmac('sha256', self::CURSOR_PREFIX . $body, $this->cursorKey(), true), 0, 16);

        return self::CURSOR_PREFIX . '.' . self::b64($body) . '.' . self::b64($mac);
    }

    /**
     * @return array{full_at:int, fingerprints:array<int,string>}|null  null = not a usable cursor for this branch + shape
     */
    private function decodeCursor(?string $since, int $branchId): ?array
    {
        try {
            if ($since === null || $since === '' || strlen($since) > self::CURSOR_MAX_LENGTH) {
                return null;
            }
            $parts = explode('.', $since);
            if (count($parts) !== 3 || $parts[0] !== self::CURSOR_PREFIX) {
                return null;
            }
            $body = self::unb64($parts[1]);
            $mac = self::unb64($parts[2]);
            if ($body === null || $mac === null || strlen($body) < 22) {
                return null;
            }
            $expected = substr(hash_hmac('sha256', self::CURSOR_PREFIX . $body, $this->cursorKey(), true), 0, 16);
            if (! hash_equals($expected, $mac)) {
                return null;
            }
            $h = unpack('Nbranch/ngeneration/nwindow/nrecent/Nfull_at/Nissued_at/Ncount', substr($body, 0, 22));
            if ((int) $h['branch'] !== $branchId || (int) $h['generation'] !== self::PACKAGE_GENERATION
                || (int) $h['window'] !== $this->cursorWindowDays() || (int) $h['recent'] !== $this->cursorRecentLimit()
                || (int) $h['full_at'] > now()->getTimestamp() + 300) {
                return null;
            }
            $fingerprints = [];
            $offset = 22;
            $length = strlen($body);
            $id = 0;
            for ($i = 0; $i < (int) $h['count']; $i++) {
                $gap = 0;
                $shift = 0;
                do {
                    if ($offset >= $length || $shift > 56) {
                        return null;
                    }
                    $byte = ord($body[$offset++]);
                    $gap |= ($byte & 0x7F) << $shift;
                    $shift += 7;
                } while ($byte & 0x80);
                if ($gap < 1 && $i > 0) {
                    return null; // ids are strictly ascending
                }
                $id += $gap;
                if ($offset + self::FINGERPRINT_BYTES > $length) {
                    return null;
                }
                $fingerprints[$id] = substr($body, $offset, self::FINGERPRINT_BYTES);
                $offset += self::FINGERPRINT_BYTES;
            }
            if ($offset !== $length) {
                return null;
            }

            return ['full_at' => (int) $h['full_at'], 'fingerprints' => $fingerprints];
        } catch (\Throwable) {
            return null;
        }
    }

    private function cursorWindowDays(): int
    {
        return max(1, min(65535, (int) config('edge.returns.cache_window_days', 14)));
    }

    private function cursorRecentLimit(): int
    {
        return min(65535, $this->recentLimit());
    }

    private function cursorKey(): string
    {
        return hash('sha256', 'edge-returnable-cursor|' . (string) config('app.key'), true);
    }

    private static function varint(int $n): string
    {
        $out = '';
        while ($n >= 0x80) {
            $out .= chr(($n & 0x7F) | 0x80);
            $n >>= 7;
        }

        return $out . chr($n);
    }

    private static function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private static function unb64(string $text): ?string
    {
        if ($text === '' || preg_match('/[^A-Za-z0-9_-]/', $text)) {
            return null;
        }
        $raw = base64_decode(strtr($text, '-_', '+/') . str_repeat('=', (4 - strlen($text) % 4) % 4), true);

        return $raw === false ? null : $raw;
    }
}
