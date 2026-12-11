<?php

namespace App\Services\Sales;

use App\Models\Tenant\Branch;
use App\Support\TenantClock;
use Carbon\CarbonInterface;
use Illuminate\Database\DeadlockException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * ORDER-DAY-NO-1 — hands out the short "order number of the day": DI-129 = the 129th Dine In order of the day at that
 * branch. Asked for by a client whose old software printed it on every KOT and bill (10 Dec 2026).
 *
 * - One count per branch + order type (DI Dine In, TA Takeaway, DL Delivery, QS Quick Sale). Website orders count in
 *   their own type (website delivery = DL, website pick-up = TA).
 * - The counting day follows the clock, not the shift: business time less 6 hours. A night's service past midnight
 *   keeps one count, and the count restarts at 06:00 even when a shift was never closed (shifts are per counter, the
 *   number is per branch).
 * - Given once, when the order is made, inside the order's own transaction; a cancelled or rolled-back order never
 *   lets two orders share a number (a rolled-back order hands its number back with the rollback).
 * - The allocator locks ONE existing counter row (seeded for every branch by the migration), so two counters making
 *   orders at the same moment wait their turn instead of reading the same number.
 * - Does not stop an order: when the counter cannot be read (a deploy's code-before-schema second, a new order type)
 *   the order is made without a number, exactly as before this change. Only a lock deadlock — which MySQL has already
 *   rolled the whole order back for — is passed on.
 *
 * Cloud only. The Edge appliance makes orders through its own services and does not call this.
 */
class OrderDayNumberService
{
    /** order_type => printed prefix. Anything else gets no number. */
    public const PREFIXES = [
        'dine_in'    => 'DI',
        'takeaway'   => 'TA',
        'delivery'   => 'DL',
        'quick_sale' => 'QS',
    ];

    /** The count restarts at this hour of business time (restaurants here serve until 1–3 am). */
    public const RESET_HOUR = 6;

    public function __construct(private readonly TenantClock $clock) {}

    /**
     * The counting day an order made at $at belongs to, in the branch's business timezone.
     */
    public function numberDay(?Branch $branch, ?CarbonInterface $at = null): string
    {
        $timezone = $this->clock->businessTimezone($branch);

        return ($at ?? now())->copy()->setTimezone($timezone)->subHours(self::RESET_HOUR)->toDateString();
    }

    /**
     * The next number for this branch + order type, as the columns to merge into SalesOrder::create():
     * ['day_no' => 'DI-129', 'day_no_date' => '2026-12-10'] — or [] when no number can be given (the order is then
     * made exactly as before, without naming the new columns).
     *
     * @return array{day_no?: string, day_no_date?: string}
     */
    public function allocate(?int $branchId, ?string $orderType, ?CarbonInterface $at = null): array
    {
        $prefix = self::PREFIXES[(string) $orderType] ?? null;
        if ($prefix === null || ! $branchId) {
            return [];
        }

        try {
            $day = $this->numberDay(Branch::find($branchId), $at);
            $conn = DB::connection('tenant');

            $number = $conn->transaction(function () use ($conn, $branchId, $orderType, $day) {
                $counter = fn () => $conn->table('order_day_counters')
                    ->where('branch_id', $branchId)
                    ->where('order_type', $orderType)
                    ->lockForUpdate()
                    ->first();

                $row = $counter();
                if ($row === null) {
                    // A branch opened after the migration seeded the counters: make its row once, then lock it.
                    $conn->table('order_day_counters')->insertOrIgnore([
                        'branch_id' => $branchId, 'order_type' => $orderType, 'number_day' => null, 'last_no' => 0,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $row = $counter();
                }

                $sameDay = $row->number_day !== null && substr((string) $row->number_day, 0, 10) === $day;
                $next = $sameDay ? ((int) $row->last_no) + 1 : 1;

                $conn->table('order_day_counters')->where('id', $row->id)->update([
                    'number_day' => $day,
                    'last_no'    => $next,
                    'updated_at' => now(),
                ]);

                return $next;
            });
        } catch (DeadlockException $e) {
            // MySQL has already rolled the WHOLE order back (and Laravel has unwound its transaction count): the order
            // cannot carry on without a number — it fails exactly as any other lock failure would, and the cashier retries.
            throw $e;
        } catch (\Throwable $e) {
            Log::warning('ORDER-DAY-NO-1: order made without a number of the day', [
                'branch_id' => $branchId, 'order_type' => $orderType, 'error' => $e->getMessage(),
            ]);

            return [];
        }

        return ['day_no' => $prefix . '-' . $number, 'day_no_date' => $day];
    }
}
