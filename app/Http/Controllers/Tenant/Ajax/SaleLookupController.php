<?php

namespace App\Http\Controllers\Tenant\Ajax;

use App\Http\Controllers\Controller;
use App\Models\Tenant\SalesOrder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * SALES-RETURN-UX-1 — Select2 lookup for returnable sales.
 *
 * Searches paid / partially_returned sales by sale no, customer name, or phone. Branch-scoped, and
 * USER-DATA-SCOPE-1: a terminal/order-type-restricted operator only finds sales on HIS terminals and
 * order types — this search was the one sales surface that still returned every order in the branch,
 * so a Takeaway cashier could pull up (and return) a Delivery sale.
 *
 * ORDER-DAY-NO-1: also finds the order number of the day ("DI-60", or just "60"), and a sale that has one shows it
 * first in its line, so the cashier can match the customer's bill by either number. A sale without one (every sale
 * before this change) shows exactly the line it always did. The last-3-digit search on sale_no is untouched.
 */
class SaleLookupController extends Controller
{
    private const PER_PAGE = 20;

    public function __invoke(Request $request): JsonResponse
    {
        $q    = trim((string) $request->input('q', ''));
        $page = max(1, (int) $request->input('page', 1));

        $user      = auth('tenant')->user();
        $branchIds = $user ? $user->branches()->pluck('branches.id') : collect();
        $scope     = app(\App\Services\Security\UserDataScope::class);
        // Named only once the column is there (a deploy runs the new code a second before the migration).
        $hasDayNo  = \Illuminate\Support\Facades\Schema::connection('tenant')->hasColumn('sales_orders', 'day_no');

        $query = SalesOrder::query()
            ->with(['branch:id,name', 'customer:id,name'])
            ->whereIn('status', ['paid', 'partially_returned'])
            ->when($branchIds->isNotEmpty(), fn ($s) => $s->whereIn('branch_id', $branchIds))
            ->when($request->filled('branch_id'), fn ($s) => $s->where('branch_id', (int) $request->input('branch_id')))
            ->when($scope->isScoped($user), fn ($s) => $scope->applyToSales($s, $user))
            ->when($q !== '', function ($s) use ($q, $hasDayNo) {
                $s->where(function ($w) use ($q, $hasDayNo) {
                    $w->where('sale_no', 'like', "%{$q}%")
                      ->orWhere('customer_name', 'like', "%{$q}%")
                      ->orWhere('customer_phone', 'like', "%{$q}%");
                    if ($hasDayNo) {
                        $w->orWhere('day_no', 'like', "%{$q}%");
                    }
                });
            })
            ->orderByDesc('id');

        $total   = (clone $query)->count();
        $records = $query->forPage($page, self::PER_PAGE)->get();

        return response()->json([
            'results' => $records->map(fn (SalesOrder $sale) => [
                'id'   => $sale->id,
                'text' => (filled($sale->day_no) ? $sale->day_no . ' — ' : '')
                    . $sale->sale_no
                    . ' — ' . ($sale->branch?->name ?? '')
                    . ' — ' . number_format((float) $sale->grand_total, 2)
                    . ($sale->customer_name ? ' — ' . $sale->customer_name : '')
                    . ' (' . $sale->sale_date?->format('Y-m-d') . ')',
            ])->values(),
            'pagination' => ['more' => ($page * self::PER_PAGE) < $total],
        ]);
    }
}
