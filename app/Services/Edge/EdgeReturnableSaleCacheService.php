<?php

namespace App\Services\Edge;

use App\Models\Edge\EdgeSyncOutbox;
use App\Models\Tenant\SalesOrder;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * OFFLINE EDGE — F1: the RETURNABLE-SALE WARM CACHE (appliance side).
 *
 * A read-only projection of the branch's returnable Cloud sales, held as SHADOW rows in the canonical sales tables
 * (sales_orders.status = 'cloud_mirror', never a report population status, never synced, never sold from) plus a
 * mapping to the Cloud identities and the Cloud's authoritative returned quantities. Cloud returns already posted
 * against those sales are mirrored as sales_returns.status = 'cloud_mirror' so the canonical allocation of remaining
 * discount/tax is exact. It is a RETURN VALIDATION CACHE — the Cloud stays the official financial truth.
 *
 * RETURNABLE (per shadow line) = sold − Cloud returned − LOCAL returns the Cloud has not yet reflected. The shadow's
 * `returned_quantity` is maintained as exactly that sum, so the canonical formula (quantity − returned_quantity) is
 * the returnable balance and two terminals serialize on the same locked rows.
 *
 * EDGE 0.9.1 (W2, contract K4) — FEWER WRITES. The 10 Dec incident's busiest writer was this cache: every trading tick
 * rewrote every mirrored row (updated_at = now) of a ~12 MB package on sales_orders, the table that broke. Now:
 *  - a package is `full` or `delta` (`mode`; a package without it — a 0.9.0 Cloud — is full). A delta carries only the
 *    sales that changed since the cursor this appliance sent; the new cursor is stored in edge_local_meta with the watermark;
 *  - NO ROW IS REWRITTEN UNCHANGED: every mirrored column is compared first and only a real difference is written (a full
 *    package of an unchanged population writes nothing but the meta row);
 *  - sales that LEFT the population (a delta's `removed`, or a mirrored sale a full package no longer carries) are PRUNED
 *    with their children — EXCEPT a sale a local return, a local outbox event, a local customer payment or a local sales
 *    ledger row still points at (the FK cascade would take those with it).
 */
class EdgeReturnableSaleCacheService
{
    public const SHADOW_STATUS = 'cloud_mirror';

    /**
     * The package modes (contract K4). They live HERE, on the appliance side: EdgeReturnableSaleProjectionService is a
     * Cloud-only class that the Branch Server package physically leaves out (config edge.artifact.exclude), so reading
     * its constant on the appliance failed every apply with an autoload include error (a live branch, 11 Dec 2026: the copy
     * was never saved and the full ~12 MB package was pulled again every tick). The Cloud projection points at these.
     */
    public const MODE_FULL = 'full';
    public const MODE_DELTA = 'delta';

    /** What a return may touch (the Cloud projection points here too — same reason as the modes above). */
    public const RETURNABLE_STATUSES = ['paid', 'partially_returned'];

    /** Columns compared as numbers (DECIMAL reads back as "700.00"); everything else compares as text / NULL. */
    private const NUMERIC = [
        'grand_total', 'delivery_charge_amount', 'discount_amount', 'quantity', 'unit_price', 'tax_amount', 'line_total',
        'unit_cost', 'sold_quantity', 'cloud_returned_quantity', 'returned_quantity',
    ];

    public function __construct(private readonly EdgeBranchContext $context)
    {
    }

    /** A package's mode: `delta` only when the Cloud says so; anything else (a 0.9.0 Cloud sends no `mode`) is full. */
    public static function packageMode(array $package): string
    {
        return ($package['mode'] ?? null) === self::MODE_DELTA ? self::MODE_DELTA : self::MODE_FULL;
    }

    /** Apply a Cloud package atomically. Returns counts. */
    public function apply(array $package): array
    {
        $meta = $this->context->requireCurrent();
        $branchId = (int) $meta->branch_id;
        if ((int) ($package['branch_id'] ?? 0) !== $branchId) {
            throw new RuntimeException('RETURNABLE_CACHE_WRONG_BRANCH: the package is not for this branch.');
        }
        $asOf = isset($package['as_of']) ? Carbon::parse($package['as_of']) : now();
        $mode = self::packageMode($package);
        $stats = ['sales' => 0, 'skipped_local' => 0, 'mirrored_returns' => 0, 'mode' => $mode,
            'inserted' => 0, 'updated' => 0, 'unchanged' => 0, 'pruned' => 0, 'prune_kept' => 0, 'skipped_bad' => 0];
        $skipped = [];
        $stored = [];

        DB::connection('tenant')->transaction(function () use ($package, $branchId, $asOf, $mode, &$stats, &$skipped, &$stored, $meta) {
            $conn = DB::connection('tenant');
            $carried = [];
            foreach (($package['sales'] ?? []) as $sale) {
                $cloudId = (int) ($sale['cloud_sales_order_id'] ?? 0);
                $carried[$cloudId] = true;
                // 0.9.3: every sale in its own savepoint — one sale the appliance cannot store (a row it does not hold, a bad
                // value) is rolled back alone, listed, and retried by a later full package; the other sales are stored.
                try {
                    $outcome = $conn->transaction(fn () => $this->applySale($conn, $sale, $branchId, $asOf));
                } catch (DeadlockException $e) {
                    throw $e; // MySQL already rolled the whole package back: fail it, the next tick retries
                } catch (Throwable $e) {
                    if ($conn->transactionLevel() !== 1) {
                        throw $e; // the outer transaction is gone (lost connection): never continue half-way
                    }
                    $skipped[$cloudId] = $this->skipReason($e);
                    $stats['skipped_bad']++;
                    continue;
                }
                if ($outcome['result'] === 'skipped_local') {
                    $stats['skipped_local']++;
                    $stored[] = $cloudId; // nothing left to retry for it
                    continue;
                }
                $stored[] = $cloudId;
                $stats['mirrored_returns'] += $outcome['mirrored'];
                $stats['sales']++;
                $stats[$outcome['result']]++;
            }

            // PRUNE what left the population: a delta names it; a full package IS the population.
            $leaving = $mode === self::MODE_DELTA
                ? array_map('intval', array_values((array) ($package['removed'] ?? [])))
                : array_values(array_filter(
                    $conn->table('edge_returnable_sales')->pluck('cloud_sales_order_id')->map(fn ($v) => (int) $v)->all(),
                    fn (int $id) => ! isset($carried[$id])
                ));
            $pruned = $this->prune($leaving);
            $stats['pruned'] = $pruned['pruned'];
            $stats['prune_kept'] = $pruned['kept'];

            $fill = [
                'returnable_cache_watermark' => (string) ($package['watermark'] ?? ''),
                'returnable_cache_as_of' => $asOf,
                'returnable_cache_refreshed_at' => now(),
            ];
            if ($this->hasCursorColumn()) {
                // K4: the cursor of THIS package (null from an older Cloud, or above the population cap → the next pull is full).
                $cursor = $package['cursor'] ?? null;
                $fill['returnable_cache_cursor'] = is_string($cursor) && $cursor !== '' ? $cursor : null;
            }
            $meta->forceFill($fill)->save();
        });

        // only after the commit: the list says what is really missing from the stored copy
        $this->skipList()->record($mode, $skipped, $stored);
        if ($skipped !== []) {
            Log::warning('Returnable cache: sales skipped, the rest stored; a later full package retries them.', [
                'mode' => $mode, 'skipped' => count($skipped), 'first' => array_slice($skipped, 0, 3, true),
            ]);
        }

        return $stats;
    }

    /**
     * Store ONE Cloud sale (inside its own savepoint). Returns the outcome for the counters.
     *
     * @return array{result: 'skipped_local'|'inserted'|'updated'|'unchanged', mirrored: int}
     */
    private function applySale($conn, array $sale, int $branchId, Carbon $asOf): array
    {
        $saleUuid = $sale['sale_uuid'] ?? null;
        // An Edge-originated sale that still exists locally IS the local truth — never shadow it.
        if ($saleUuid && SalesOrder::on('tenant')->where('sale_uuid', $saleUuid)->where('status', '!=', self::SHADOW_STATUS)->exists()) {
            return ['result' => 'skipped_local', 'mirrored' => 0];
        }
        $map = $conn->table('edge_returnable_sales')->where('cloud_sales_order_id', (int) $sale['cloud_sales_order_id'])->lockForUpdate()->first();
        $writes = 0;
        if ($map) {
            $localSaleId = (int) $map->local_sales_order_id;
            // REFRESH RULE (gap C): the mirrored row FOLLOWS the Cloud — totals AND every presentation fact the Recent
            // Orders row reads (table / waiter / channel / rider re-resolved against the bootstrapped rows, customer,
            // vehicle, order type, payment status, dates). The Cloud status lives on the mapping (cloud_status): a
            // sale cancelled after it was mirrored stops being returnable on this package, with no duplicate row.
            // 0.9.1: written only where a value really differs.
            $writes += $this->refreshShadowSale($localSaleId, $sale);
            $writes += $this->refreshMapping($map, $sale);
            $inserted = false;
        } else {
            $localSaleId = $this->insertShadowSale($sale, $branchId);
            $conn->table('edge_returnable_sales')->insert([
                'cloud_sales_order_id' => (int) $sale['cloud_sales_order_id'], 'local_sales_order_id' => $localSaleId, 'sale_uuid' => $saleUuid,
                'sale_no' => (string) $sale['sale_no'], 'cloud_status' => (string) $sale['status'], 'cloud_updated_at' => $this->instant($sale['updated_at'] ?? null),
                'refreshed_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]);
            $map = $conn->table('edge_returnable_sales')->where('local_sales_order_id', $localSaleId)->first();
            $inserted = true;
        }
        [$lineMap, $lineWrites] = $this->upsertShadowLines($map, $localSaleId, $sale['lines'] ?? []);
        $writes += $lineWrites;
        $mirrored = $this->mirrorCloudReturns($localSaleId, $lineMap, $sale['returns'] ?? []);
        $writes += $mirrored;
        $writes += $this->upsertShadowPayments($localSaleId, $sale['payments'] ?? []);
        $writes += $this->recomputeReturnedQuantities($localSaleId, $lineMap, $asOf);

        return ['result' => $inserted ? 'inserted' : ($writes > 0 ? 'updated' : 'unchanged'), 'mirrored' => $mirrored];
    }

    /** Why a sale was not stored — the database's own reason (never the SQL with its values: customer data stays out). */
    private function skipReason(Throwable $e): string
    {
        $reason = $e instanceof QueryException && is_string($e->errorInfo[2] ?? null) && $e->errorInfo[2] !== ''
            ? 'SQLSTATE ' . ($e->errorInfo[0] ?? '?') . ': ' . $e->errorInfo[2]
            : class_basename($e) . ': ' . Str::before($e->getMessage(), ' (Connection:');

        return mb_substr($reason, 0, 300);
    }

    public function skipList(): EdgeReturnableSkipList
    {
        return app(EdgeReturnableSkipList::class);
    }

    /** The cursor column arrives with an Edge migration; a schema not yet upgraded keeps working (full pulls). */
    private function hasCursorColumn(): bool
    {
        try {
            return Schema::connection('tenant')->hasColumn('edge_local_meta', 'returnable_cache_cursor');
        } catch (\Throwable) {
            return false;
        }
    }

    /** Is this local sales_orders row a shadow of a Cloud sale? */
    public function isShadow(SalesOrder $sale): bool
    {
        return (string) $sale->status === self::SHADOW_STATUS;
    }

    /** Mapping row for a shadow sale (cloud ids), or null for a local sale. */
    public function mappingFor(int $localSaleId): ?object
    {
        return DB::connection('tenant')->table('edge_returnable_sales')->where('local_sales_order_id', $localSaleId)->first();
    }

    /**
     * THE RETURN GUARD — what the return flow may touch (search / open / post), on both kinds of local row:
     *   - a LOCAL sale whose own status is returnable (paid / partially_returned);
     *   - a MIRRORED Cloud sale (status cloud_mirror) whose CLOUD status is returnable.
     * Since gap C the mirror also carries the Recent Orders population (cancelled sales included), so the shadow marker
     * alone is no longer "returnable": the Cloud status on the mapping decides, exactly as RETURNABLE_STATUSES decides Online.
     *
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query  a sales_orders query
     */
    public static function scopeReturnable($query, string $table = 'sales_orders')
    {
        return $query->where(function ($w) use ($table) {
            $w->whereIn("{$table}.status", self::RETURNABLE_STATUSES)
                ->orWhere(function ($shadow) use ($table) {
                    $shadow->where("{$table}.status", self::SHADOW_STATUS)
                        ->whereExists(function ($exists) use ($table) {
                            $exists->selectRaw('1')->from('edge_returnable_sales as rs')
                                ->whereColumn('rs.local_sales_order_id', "{$table}.id")
                                ->whereIn('rs.cloud_status', self::RETURNABLE_STATUSES);
                        });
                });
        });
    }

    /** @return array<int,int> local line id => cloud line id */
    public function cloudLineIds(int $localSaleId): array
    {
        $map = $this->mappingFor($localSaleId);
        if (! $map) {
            return [];
        }

        return DB::connection('tenant')->table('edge_returnable_sale_lines')->where('returnable_sale_id', $map->id)
            ->pluck('cloud_sales_order_line_id', 'local_sales_order_line_id')->map(fn ($v) => (int) $v)->all();
    }

    /**
     * The freshness PROOF for returning a Cloud sale offline: the cache equals the watermark the Cloud last advertised,
     * or was refreshed strictly after the last acknowledged heartbeat.
     *
     * @return array{ok:bool, reasons:array<int,string>, watermark:?string, as_of:?string}
     */
    public function freshness(): array
    {
        $meta = $this->context->current();
        if (! $meta) {
            return ['ok' => false, 'reasons' => ['appliance not bound'], 'watermark' => null, 'as_of' => null];
        }
        $seen = $meta->standby_returnable_watermark_seen !== null ? (string) $meta->standby_returnable_watermark_seen : null;
        $cached = $meta->returnable_cache_watermark !== null ? (string) $meta->returnable_cache_watermark : null;
        $asOf = $meta->returnable_cache_as_of ? Carbon::parse($meta->returnable_cache_as_of) : null;
        $lastAck = $meta->authority_last_ack_at ? Carbon::parse($meta->authority_last_ack_at) : null;
        $reasons = [];
        $ok = false;
        if ($cached === null) {
            $reasons[] = 'no returnable-sale information has been received from the Cloud';
        } elseif ($seen === null) {
            $reasons[] = 'the Cloud never advertised a returnable-sale watermark';
        } elseif ($cached === $seen) {
            $ok = true;
        } elseif ($asOf !== null && $lastAck !== null && $asOf->greaterThan($lastAck)) {
            $ok = true;
        } else {
            $reasons[] = 'the returnable-sale information does not equal the last advertised Cloud position';
        }

        $skippedCount = $this->skipList()->count();
        $note = $skippedCount > 0
            ? $skippedCount . ' Online ' . ($skippedCount === 1 ? 'bill' : 'bills') . ' could not be stored (cannot be returned offline); retried automatically'
            : null;

        return ['ok' => $ok, 'reasons' => $reasons, 'watermark' => $cached, 'as_of' => $asOf?->toIso8601String(), 'skipped' => $skippedCount, 'note' => $note];
    }

    /** A Cloud id is stored only when the bootstrapped local row exists (FK-safe); otherwise NULL — Online's relation would be null too. */
    private function localIdIfKnown(array $sale, string $key, string $table): ?int
    {
        if (empty($sale[$key])) {
            return null;
        }

        return DB::connection('tenant')->table($table)->where('id', (int) $sale[$key])->exists() ? (int) $sale[$key] : null;
    }

    /**
     * The presentation facts the Recent Orders row (App\Support\Pos\RecentOrders) reads from a mirrored sale — written on
     * insert AND on every refresh so the row follows the Cloud (table moved, customer attached, status of payment …).
     * Relation ids are resolved against the bootstrapped config rows by identity: the label Online renders through
     * `restaurantTable.table_no` is rendered here through the same relation on the same row (shipped by bootstrap /
     * config refresh); an id the appliance does not hold yet stays NULL until the next package re-resolves it.
     */
    private function presentationColumns(array $sale): array
    {
        return [
            'customer_id' => $this->localIdIfKnown($sale, 'customer_id', 'customers'),
            'customer_name' => $sale['customer_name'] ?? null,
            'customer_phone' => $sale['customer_phone'] ?? null,
            'restaurant_waiter_id' => $this->localIdIfKnown($sale, 'restaurant_waiter_id', 'restaurant_waiters'),
            'restaurant_table_id' => $this->localIdIfKnown($sale, 'restaurant_table_id', 'restaurant_tables'),
            'delivery_channel_id' => $this->localIdIfKnown($sale, 'delivery_channel_id', 'delivery_channels'),
            'delivery_rider_id' => $this->localIdIfKnown($sale, 'delivery_rider_id', 'delivery_riders'),
            'vehicle_number' => $sale['vehicle_number'] ?? null,
            'order_type' => (string) ($sale['order_type'] ?? 'takeaway'),
            'payment_status' => (string) ($sale['payment_status'] ?? 'paid'),
            'sale_date' => $this->instant($sale['sale_date'] ?? null) ?? now()->format('Y-m-d H:i:s'),
            'completed_at' => $this->instant($sale['completed_at'] ?? null) ?? $this->instant($sale['sale_date'] ?? null) ?? now()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * A package instant (ISO-8601 with offset) as the app-timezone DATETIME string the tables hold. The refresh path writes
     * through the query builder, where a raw "+00:00" literal would be re-read by MySQL in the SESSION time zone and shift
     * the sale by the branch offset; the model cast on insert does the same conversion, so both paths store one instant.
     */
    private function instant(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse((string) $value)->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }

    /**
     * 0.9.1 — the refresh of an existing shadow sale, written only where a value differs. A package instant that is missing
     * never overwrites a stored one with "now" (the insert path's fallback is for a new row only).
     *
     * @return int 1 when the row was written, 0 when it already matched
     */
    private function refreshShadowSale(int $localSaleId, array $sale): int
    {
        $new = $this->presentationColumns($sale) + [
            'grand_total' => (float) $sale['grand_total'], 'delivery_charge_amount' => (float) ($sale['delivery_charge_amount'] ?? 0),
            'discount_amount' => (float) ($sale['discount_amount'] ?? 0), 'business_date' => $sale['business_date'] ?? null,
        ];
        if (($sale['sale_date'] ?? null) === null || $sale['sale_date'] === '') {
            unset($new['sale_date']);
            if (($sale['completed_at'] ?? null) === null || $sale['completed_at'] === '') {
                unset($new['completed_at']);
            }
        }
        $current = (array) DB::connection('tenant')->table('sales_orders')->where('id', $localSaleId)->first(array_keys($new));

        return $this->updateIfChanged('sales_orders', $localSaleId, $current, $new);
    }

    /** @return int 1 when the mapping row was written */
    private function refreshMapping(object $map, array $sale): int
    {
        $new = ['cloud_status' => (string) $sale['status'], 'cloud_updated_at' => $this->instant($sale['updated_at'] ?? null)];
        $changed = $this->changedColumns((array) $map, $new);
        if ($changed === []) {
            return 0;
        }
        DB::connection('tenant')->table('edge_returnable_sales')->where('id', $map->id)->update($changed + ['refreshed_at' => now(), 'updated_at' => now()]);

        return 1;
    }

    /** Write only the columns whose value differs (+ updated_at). @return int 1 when written */
    private function updateIfChanged(string $table, int $id, array $current, array $new): int
    {
        $changed = $this->changedColumns($current, $new);
        if ($changed === []) {
            return 0;
        }
        DB::connection('tenant')->table($table)->where('id', $id)->update($changed + ['updated_at' => now()]);

        return 1;
    }

    /** @return array<string,mixed> the subset of $new whose value differs from $current */
    private function changedColumns(array $current, array $new): array
    {
        $changed = [];
        foreach ($new as $column => $value) {
            if (! self::sameValue($current[$column] ?? null, $value, in_array($column, self::NUMERIC, true))) {
                $changed[$column] = $value;
            }
        }

        return $changed;
    }

    private static function sameValue(mixed $stored, mixed $incoming, bool $numeric): bool
    {
        if ($stored === null || $incoming === null) {
            return $stored === null && $incoming === null;
        }
        if ($numeric) {
            return is_numeric($stored) && is_numeric($incoming) && abs((float) $stored - (float) $incoming) < 0.0005;
        }
        if (is_bool($stored) || is_bool($incoming)) {
            return (int) $stored === (int) $incoming;
        }

        return (string) $stored === (string) $incoming;
    }

    private function insertShadowSale(array $sale, int $branchId): int
    {
        $terminalId = $this->localIdIfKnown($sale, 'terminal_id', 'terminals');
        $userId = $this->localIdIfKnown($sale, 'created_by_user_id', 'users');

        $row = new SalesOrder($this->presentationColumns($sale) + [
            'sale_no' => (string) $sale['sale_no'],
            'client_uuid' => null,
            'branch_id' => $branchId,
            'terminal_id' => $terminalId,
            'order_source' => 'pos',
            'business_date' => $sale['business_date'] ?? null,
            'subtotal' => (float) ($sale['subtotal'] ?? 0),
            'discount_type' => in_array((string) ($sale['discount_type'] ?? 'none'), ['none', 'fixed', 'percent'], true) ? (string) ($sale['discount_type'] ?? 'none') : 'none',
            'discount_value' => (float) ($sale['discount_value'] ?? 0),
            'discount_amount' => (float) ($sale['discount_amount'] ?? 0),
            'promo_code' => $sale['promo_code'] ?? null,
            'tax_amount' => (float) ($sale['tax_amount'] ?? 0),
            'service_charge_amount' => (float) ($sale['service_charge_amount'] ?? 0),
            'delivery_charge_amount' => (float) ($sale['delivery_charge_amount'] ?? 0),
            'tip_amount' => (float) ($sale['tip_amount'] ?? 0),
            'grand_total' => (float) ($sale['grand_total'] ?? 0),
            'paid_amount' => (float) ($sale['paid_amount'] ?? $sale['grand_total'] ?? 0),
            'change_amount' => (float) ($sale['change_amount'] ?? 0),
            'status' => self::SHADOW_STATUS,
            'inventory_posted' => true,
            'created_by_user_id' => $userId,
        ]);
        if (! empty($sale['sale_uuid'])) {
            $row->sale_uuid = (string) $sale['sale_uuid'];
        }
        $row->save();

        return (int) $row->id;
    }

    /** @return array{0: array<int,int>, 1: int} [cloud line id => local line id, rows written] */
    private function upsertShadowLines(object $map, int $localSaleId, array $lines): array
    {
        $conn = DB::connection('tenant');
        $mapped = $conn->table('edge_returnable_sale_lines')->where('returnable_sale_id', $map->id)->get()->keyBy(fn ($r) => (int) $r->cloud_sales_order_line_id);
        $lineMap = $mapped->map(fn ($r) => (int) $r->local_sales_order_line_id)->all();
        $localLines = $lineMap === [] ? collect() : $conn->table('sales_order_lines')->whereIn('id', array_values($lineMap))->get()->keyBy(fn ($r) => (int) $r->id);
        $writes = 0;
        // Two passes: parents first so component rows can reference their local parent.
        $ordered = collect($lines)->sortBy(fn ($l) => empty($l['parent_cloud_line_id']) ? 0 : 1)->values()->all();
        foreach ($ordered as $l) {
            $cloudLineId = (int) $l['cloud_line_id'];
            $parentLocal = ! empty($l['parent_cloud_line_id']) ? ($lineMap[(int) $l['parent_cloud_line_id']] ?? null) : null;
            $unitCode = $l['unit_code'] ?? null;
            if (isset($lineMap[$cloudLineId])) {
                $localLineId = $lineMap[$cloudLineId];
                $writes += $this->updateIfChanged('sales_order_lines', $localLineId, (array) ($localLines->get($localLineId) ?? []), [
                    'quantity' => (float) $l['quantity'], 'unit_price' => (float) $l['unit_price'], 'discount_amount' => (float) ($l['discount_amount'] ?? 0),
                    'tax_amount' => (float) ($l['tax_amount'] ?? 0), 'line_total' => (float) $l['line_total'], 'unit_cost' => (float) ($l['unit_cost'] ?? 0),
                    'parent_sales_order_line_id' => $parentLocal,
                ]);
                $mappedRow = $mapped->get($cloudLineId);
                $writes += $this->updateIfChanged('edge_returnable_sale_lines', (int) $mappedRow->id, (array) $mappedRow, [
                    'sold_quantity' => (float) $l['quantity'], 'cloud_returned_quantity' => (float) ($l['returned_quantity'] ?? 0),
                    'unit_code' => $unitCode, 'unit_type' => $l['unit_type'] ?? null,
                ]);
                continue;
            }
            $localLineId = $conn->table('sales_order_lines')->insertGetId([
                'sales_order_id' => $localSaleId,
                'line_kind' => (string) ($l['line_kind'] ?? 'standard'),
                'combo_id' => $l['combo_id'] ?? null,
                'parent_sales_order_line_id' => $parentLocal,
                'product_id' => (int) $l['product_id'],
                'product_variant_id' => $l['product_variant_id'] ?? null,
                'product_name' => (string) ($l['product_name'] ?? ''),
                'unit_code' => $unitCode,
                'quantity' => (float) $l['quantity'],
                'returned_quantity' => (float) ($l['returned_quantity'] ?? 0),
                'unit_price' => (float) $l['unit_price'],
                'unit_cost' => (float) ($l['unit_cost'] ?? 0),
                'cost_total' => 0,
                'discount_amount' => (float) ($l['discount_amount'] ?? 0),
                'tax_amount' => (float) ($l['tax_amount'] ?? 0),
                'line_total' => (float) $l['line_total'],
                'line_uuid' => $l['line_uuid'] ?? null,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            $conn->table('edge_returnable_sale_lines')->insert([
                'returnable_sale_id' => $map->id, 'cloud_sales_order_line_id' => $cloudLineId, 'local_sales_order_line_id' => $localLineId,
                'sold_quantity' => (float) $l['quantity'], 'cloud_returned_quantity' => (float) ($l['returned_quantity'] ?? 0),
                'unit_code' => $unitCode, 'unit_type' => $l['unit_type'] ?? null, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $lineMap[$cloudLineId] = $localLineId;
            $writes++;
        }

        return [$lineMap, $writes];
    }

    /** Mirror the Cloud's posted returns (status cloud_mirror) so remaining discount/tax allocation is exact. */
    private function mirrorCloudReturns(int $localSaleId, array $lineMap, array $returns): int
    {
        $conn = DB::connection('tenant');
        $n = 0;
        foreach ($returns as $r) {
            $cloudReturnId = (int) $r['cloud_return_id'];
            if ($conn->table('sales_returns')->where('edge_cloud_sales_return_id', $cloudReturnId)->exists()) {
                continue;
            }
            $returnId = $conn->table('sales_returns')->insertGetId([
                'return_no' => 'CLOUD-' . (string) $r['return_no'],
                'sales_order_id' => $localSaleId,
                'branch_id' => (int) $this->context->requireCurrent()->branch_id,
                'return_date' => $r['return_date'] ?? now(),
                'business_date' => $r['business_date'] ?? null,
                'subtotal' => (float) ($r['subtotal'] ?? 0), 'discount_amount' => (float) ($r['discount_amount'] ?? 0), 'tax_amount' => (float) ($r['tax_amount'] ?? 0),
                'delivery_charge_amount' => (float) ($r['delivery_charge_amount'] ?? 0), 'grand_total' => (float) ($r['grand_total'] ?? 0),
                'refund_method' => $r['refund_method'] ?? null, 'refund_amount' => (float) ($r['refund_amount'] ?? 0),
                'status' => self::SHADOW_STATUS, 'edge_origin' => 'cloud_mirror', 'edge_cloud_sales_return_id' => $cloudReturnId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
            foreach (($r['lines'] ?? []) as $rl) {
                $localLine = $lineMap[(int) $rl['cloud_line_id']] ?? null;
                if ($localLine === null) {
                    continue;
                }
                $conn->table('sales_return_lines')->insert([
                    'sales_return_id' => $returnId, 'sales_order_line_id' => $localLine, 'product_id' => (int) $rl['product_id'],
                    'product_variant_id' => $rl['product_variant_id'] ?? null, 'quantity' => (float) $rl['quantity'], 'unit_price' => (float) ($rl['unit_price'] ?? 0),
                    'discount_amount' => (float) ($rl['discount_amount'] ?? 0), 'tax_amount' => (float) ($rl['tax_amount'] ?? 0), 'line_total' => (float) ($rl['line_total'] ?? 0),
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
            $n++;
        }

        return $n;
    }

    /** Tenders are mirrored once (a sale's payments never change after it is paid). @return int rows written */
    private function upsertShadowPayments(int $localSaleId, array $payments): int
    {
        $conn = DB::connection('tenant');
        if ($conn->table('sale_payments')->where('sales_order_id', $localSaleId)->exists()) {
            return 0;
        }
        $n = 0;
        foreach ($payments as $p) {
            if (! $conn->table('payment_methods')->where('id', (int) $p['payment_method_id'])->exists()) {
                continue;
            }
            $row = new \App\Models\Tenant\SalePayment([
                'sales_order_id' => $localSaleId, 'payment_method_id' => (int) $p['payment_method_id'], 'amount' => (float) $p['amount'],
                'tendered_amount' => $p['tendered_amount'] ?? null, 'change_amount' => (float) ($p['change_amount'] ?? 0), 'transaction_ref' => $p['transaction_ref'] ?? null,
            ]);
            $row->payment_uuid = (string) Str::ulid();
            $row->save();
            $n++;
        }

        return $n;
    }

    /**
     * shadow.returned_quantity = Cloud returned + LOCAL returns of this line the Cloud has not yet reflected
     * (their return event is not acknowledged, or was acknowledged after the package was taken).
     * 0.9.1: written only when the sum differs from what the line holds. @return int rows written
     */
    private function recomputeReturnedQuantities(int $localSaleId, array $lineMap, Carbon $asOf): int
    {
        $conn = DB::connection('tenant');
        $writes = 0;
        foreach ($lineMap as $cloudLineId => $localLineId) {
            $cloudReturned = (float) $conn->table('edge_returnable_sale_lines')->where('cloud_sales_order_line_id', $cloudLineId)->value('cloud_returned_quantity');
            $localPending = (float) $conn->table('sales_return_lines as rl')
                ->join('sales_returns as r', 'r.id', '=', 'rl.sales_return_id')
                ->leftJoin('edge_sync_outbox as o', 'o.sale_uuid', '=', 'r.edge_return_uuid')
                ->where('rl.sales_order_line_id', $localLineId)
                ->where('r.status', 'posted')->where('r.edge_origin', 'local')
                ->where(function ($q) use ($asOf) {
                    $q->whereNull('o.acknowledged_at')->orWhere('o.acknowledged_at', '>', $asOf)
                        ->orWhere('o.state', '!=', EdgeSyncOutbox::STATE_ACKNOWLEDGED);
                })
                ->sum('rl.quantity');
            $current = $conn->table('sales_order_lines')->where('id', $localLineId)->value('returned_quantity');
            $writes += $this->updateIfChanged('sales_order_lines', (int) $localLineId, ['returned_quantity' => $current], ['returned_quantity' => $cloudReturned + $localPending]);
        }

        return $writes;
    }

    /**
     * K4 PRUNE — drop mirrored Cloud sales (and, by the FK cascade, their shadow lines, tenders and mirrored returns) that left
     * the population. NEVER a sale something local still points at: a local (non-mirror) return, an outbox event (its own
     * sale_uuid, or a pending return envelope's original.cloud_sales_order_id), a local customer payment or sales-ledger row.
     * The DELETE re-checks the two facts the cascade would destroy (status cloud_mirror, no non-mirror return) in SQL.
     *
     * @param  int[]  $cloudIds
     * @return array{pruned:int, kept:int}
     */
    private function prune(array $cloudIds): array
    {
        $cloudIds = array_values(array_unique(array_filter(array_map('intval', $cloudIds), fn (int $v) => $v > 0)));
        if ($cloudIds === []) {
            return ['pruned' => 0, 'kept' => 0];
        }
        $conn = DB::connection('tenant');
        $maps = collect();
        foreach (array_chunk($cloudIds, 500) as $chunk) {
            $maps = $maps->concat($conn->table('edge_returnable_sales')->whereIn('cloud_sales_order_id', $chunk)->get(['id', 'cloud_sales_order_id', 'local_sales_order_id']));
        }
        $pruned = 0;
        $kept = 0;
        foreach ($maps->chunk(200) as $chunk) {
            $keep = $this->referencedShadows($chunk->all());
            $candidates = $chunk->reject(fn ($m) => isset($keep[(int) $m->local_sales_order_id]));
            $kept += $chunk->count() - $candidates->count();
            if ($candidates->isEmpty()) {
                continue;
            }
            $localIds = $candidates->pluck('local_sales_order_id')->map(fn ($v) => (int) $v)->values()->all();
            $conn->table('sales_orders')->whereIn('id', $localIds)->where('status', self::SHADOW_STATUS)
                ->whereNotExists(function ($q) {
                    $q->selectRaw('1')->from('sales_returns as r')->whereColumn('r.sales_order_id', 'sales_orders.id')
                        ->where(fn ($w) => $w->whereNull('r.edge_origin')->orWhere('r.edge_origin', '!=', 'cloud_mirror'));
                })
                ->delete();
            $still = $conn->table('sales_orders')->whereIn('id', $localIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
            $gone = array_values(array_diff($localIds, $still));
            if ($gone !== []) {
                $conn->table('edge_returnable_sales')->whereIn('local_sales_order_id', $gone)->delete(); // + mapping lines (cascade)
            }
            $pruned += count($gone);
            $kept += count($still);
        }

        return ['pruned' => $pruned, 'kept' => $kept];
    }

    /**
     * @param  list<object>  $maps  edge_returnable_sales rows (id, cloud_sales_order_id, local_sales_order_id)
     * @return array<int,true>  local sale ids that must stay
     */
    private function referencedShadows(array $maps): array
    {
        $conn = DB::connection('tenant');
        $localIds = array_map(fn ($m) => (int) $m->local_sales_order_id, $maps);
        $localByCloud = [];
        foreach ($maps as $m) {
            $localByCloud[(int) $m->cloud_sales_order_id] = (int) $m->local_sales_order_id;
        }
        $keep = [];
        // (a) a local (non-mirror) return on the mirrored sale
        foreach ($conn->table('sales_returns')->whereIn('sales_order_id', $localIds)
            ->where(fn ($w) => $w->whereNull('edge_origin')->orWhere('edge_origin', '!=', 'cloud_mirror'))
            ->pluck('sales_order_id') as $id) {
            $keep[(int) $id] = true;
        }
        // (b) an outbox event carrying the mirrored sale's own uuid
        $uuids = $conn->table('sales_orders')->whereIn('id', $localIds)->whereNotNull('sale_uuid')->pluck('id', 'sale_uuid')->all();
        if ($uuids !== []) {
            foreach ($conn->table('edge_sync_outbox')->whereIn('sale_uuid', array_keys($uuids))->pluck('sale_uuid') as $uuid) {
                $keep[(int) $uuids[$uuid]] = true;
            }
        }
        // (c) a return envelope still on its way to the Cloud that names the mirrored sale as its original
        foreach ($conn->table('edge_sync_outbox')->where('state', '!=', EdgeSyncOutbox::STATE_ACKNOWLEDGED)
            ->where('envelope_schema_version', 'like', 'edge-return-envelope%')->pluck('envelope') as $envelope) {
            $original = json_decode((string) $envelope, true)['original']['cloud_sales_order_id'] ?? null;
            if (is_numeric($original) && isset($localByCloud[(int) $original])) {
                $keep[$localByCloud[(int) $original]] = true;
            }
        }
        // (d) + (e) a local customer payment / sales-ledger row on the mirrored sale (their FK would silently become NULL)
        foreach (['customer_payments', 'sales_ledgers'] as $table) {
            if (Schema::connection('tenant')->hasTable($table)) {
                foreach ($conn->table($table)->whereIn('sales_order_id', $localIds)->pluck('sales_order_id') as $id) {
                    $keep[(int) $id] = true;
                }
            }
        }

        return $keep;
    }
}
