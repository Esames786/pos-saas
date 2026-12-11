<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\PaymentMethod;
use App\Models\Tenant\SalesOrder;
use App\Models\Tenant\SalesOrderLine;
use App\Models\Tenant\Shift;
use App\Services\Sales\SalesService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class SplitBillController extends Controller
{
    public function create(SalesOrder $salesOrder)
    {
        $salesOrder->load([
            'branch',
            'terminal',
            'customer',
            'restaurantTableSession.table',
            'restaurantTableSession.salesOrders',
            'restaurantWaiter',
            'lines.product.unit',
            'lines.variant',
        ]);

        if ($salesOrder->status !== 'held') {
            return back()->withErrors(['sale' => 'Only held sales can be split.']);
        }

        return view('tenant.sales-orders.split-bill', [
            'salesOrder'     => $salesOrder,
            'paymentMethods' => PaymentMethod::where('is_active', true)->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request, SalesOrder $salesOrder, SalesService $salesService)
    {
        app(\App\Services\Edge\BranchOperatingModeService::class)
            ->assertSaleMutationAllowed(\App\Models\Tenant\Branch::findOrFail($salesOrder->branch_id));

        $data = $request->validate([
            'notes'                          => ['nullable', 'string'],
            'lines'                          => ['required', 'array'],
            'lines.*.sales_order_line_id'    => ['nullable', 'exists:sales_order_lines,id'],
            'lines.*.quantity'               => ['nullable', 'numeric', 'min:0.001'],
        ]);

        $selectedLines = collect($data['lines'])
            ->filter(fn ($line) => !empty($line['sales_order_line_id']) && !empty($line['quantity']))
            ->values();

        if ($selectedLines->isEmpty()) {
            return back()->withErrors(['split' => 'Select at least one item quantity to split.'])->withInput();
        }

        try {
            $splitSale = DB::connection('tenant')->transaction(function () use ($salesOrder, $selectedLines, $data, $salesService) {
                $salesOrder->refresh()->load(['lines.product', 'lines.variant']);

                if ($salesOrder->status !== 'held') {
                    throw new RuntimeException('Only held sales can be split.');
                }

                $terminalId = $salesOrder->terminal_id;
                $shiftId    = $salesOrder->shift_id;

                if (!$shiftId) {
                    $openShift = Shift::where('branch_id', $salesOrder->branch_id)
                        ->where('status', 'open')
                        ->when($terminalId, fn ($q) => $q->where('terminal_id', $terminalId))
                        ->latest('opened_at')
                        ->first();
                    $shiftId = $openShift?->id;
                }

                // A split child is the SAME check money-wise: it inherits the parent's business
                // date (never recomputed from "now"), so splitting after midnight cannot move part
                // of a bill onto a different business day. Legacy orders fall back to their shift.
                $businessDate = $salesOrder->business_date?->toDateString()
                    ?? optional(Shift::find($shiftId))->business_date?->toDateString();

                $newSale = SalesOrder::create([
                    'sale_no'                     => $salesService->nextSaleNo(),
                    'branch_id'                   => $salesOrder->branch_id,
                    'terminal_id'                 => $terminalId,
                    'shift_id'                    => $shiftId,
                    'customer_id'                 => $salesOrder->customer_id,
                    'restaurant_floor_id'          => $salesOrder->restaurant_floor_id,
                    'restaurant_table_id'          => $salesOrder->restaurant_table_id,
                    'restaurant_table_session_id'  => $salesOrder->restaurant_table_session_id,
                    'restaurant_waiter_id'         => $salesOrder->restaurant_waiter_id,
                    'customer_name'               => $salesOrder->customer_name,
                    'customer_phone'              => $salesOrder->customer_phone,
                    'customer_email'              => $salesOrder->customer_email,
                    'order_source'                => $salesOrder->order_source,
                    'order_type'                  => $salesOrder->order_type,
                    // SALE-DATE-TRUTH-1: waqt bhi business date ki tarah PARENT se aata hai.
                    // Split child wohi check hai — khana tab manga gaya tha jab asal bill
                    // khula, na ke jab usay taqseem kiya gaya. now() likhne se child ki
                    // receipt taqseem ka waqt dikhati, jo kabhi kisi ne order nahi kiya.
                    'sale_date'                   => $salesOrder->sale_date ?? now(),
                    'business_date'               => $businessDate,
                    'subtotal'                    => 0,
                    'discount_type'               => 'none',
                    'discount_value'              => 0,
                    'discount_amount'             => 0,
                    'tax_amount'                  => 0,
                    'grand_total'                 => 0,
                    'paid_amount'                 => 0,
                    'change_amount'               => 0,
                    // Split creates a NEW HELD order (never auto-paid). Each split order is
                    // paid individually later from the POS. The table/waiter/session are kept.
                    'status'                      => 'held',
                    'inventory_posted'            => false,
                    'created_by_user_id'          => auth('tenant')->id(),
                    'notes'                       => $data['notes'] ?? 'Split from ' . $salesOrder->sale_no,
                ]
                    // ORDER-DAY-NO-1: a split child is the same check — it keeps the parent's number of the day (DI-129),
                    // never takes a new one. Named only when the parent has one (an order made before this change has none).
                    + (filled($salesOrder->day_no) ? ['day_no' => $salesOrder->day_no, 'day_no_date' => $salesOrder->day_no_date?->toDateString()] : []));

                $subtotal    = 0;
                $discountTotal = 0;
                $taxTotal    = 0;
                $grandTotal  = 0;

                foreach ($selectedLines as $lineInput) {
                    $heldLine = SalesOrderLine::with(['product', 'variant'])
                        ->where('sales_order_id', $salesOrder->id)
                        ->findOrFail($lineInput['sales_order_line_id']);

                    // DEAL-WHOLE-SPLIT-1: a deal moves WHOLE. Its items are not rows of their own on this page — they
                    // follow their deal below. Moving one alone left the deal's price on one bill and its food on the
                    // other (and, with DEAL-SPLIT-REPORT-1, the report could no longer split it).
                    if (($heldLine->line_kind ?? 'standard') === 'component' && $heldLine->parent_sales_order_line_id) {
                        throw new RuntimeException($heldLine->product_name . ' is part of a deal — split the deal itself; its items go with it.');
                    }

                    $splitQty     = \App\Support\LineQuantity::normalize($lineInput['quantity'], (string) $heldLine->product_name);
                    $availableQty = (float) $heldLine->quantity;

                    if ($splitQty <= 0) {
                        continue;
                    }

                    // W2-B: a pack line splits in whole packs and a counted item in whole pieces — unless it moves
                    // everything the line holds (a line split in the past may hold a part).
                    $countedLine = \App\Support\CounterPacks::sizeOf($heldLine) > 0 || ! \App\Support\LineQuantity::partsAllowed($heldLine->product?->unit);
                    if ($countedLine && ! \App\Support\LineQuantity::isWhole($splitQty) && abs($splitQty - $availableQty) > 0.0005) {
                        throw new RuntimeException(\App\Support\LineQuantity::wholeMessage((string) $heldLine->product_name,
                            \App\Support\CounterPacks::sizeOf($heldLine) > 0 ? (string) ($heldLine->unit_code ?: '') : \App\Support\LineQuantity::unitName($heldLine->product?->unit), $splitQty));
                    }

                    $isDeal = ($heldLine->line_kind ?? 'standard') === 'combo_header';
                    if ($isDeal && ! \App\Support\LineQuantity::isWhole($splitQty) && abs($splitQty - $availableQty) > 0.0005) {
                        throw new RuntimeException($heldLine->product_name . ' is a deal — it splits in whole deals, not ' . \App\Support\LineQuantity::show($splitQty) . '.');
                    }

                    if ($splitQty > $availableQty + 0.0001) {
                        throw new RuntimeException('Split quantity exceeds available quantity for ' . $heldLine->product_name . '.');
                    }

                    $ratio = $availableQty > 0 ? $splitQty / $availableQty : 0;

                    // The deal's items, read before the deal line moves (a fully moved deal line is deleted).
                    $items = $isDeal
                        ? SalesOrderLine::where('sales_order_id', $salesOrder->id)->where('parent_sales_order_line_id', $heldLine->id)->orderBy('id')->get()
                        : collect();

                    // DEAL-SPLIT-REPORT-1: moved lines keep the parts they were sold with (or none).
                    [$moved, $newDealLine] = \App\Support\DealSplit::copying(fn () => $this->moveLine($newSale, $heldLine, $splitQty, $ratio, null));
                    foreach ($items as $item) {
                        $itemQty = round((float) $item->quantity * $ratio, 3);
                        if ($itemQty <= 0) {
                            continue;
                        }
                        $itemRatio = min($itemQty / max((float) $item->quantity, 0.000001), 1);
                        [$itemMoved] = \App\Support\DealSplit::copying(fn () => $this->moveLine($newSale, $item, $itemQty, $itemRatio, $newDealLine->id));
                        foreach ($itemMoved as $k => $v) {
                            $moved[$k] += $v;
                        }
                    }

                    $subtotal      += $moved['subtotal'];
                    $discountTotal += $moved['discount'];
                    $taxTotal      += $moved['tax'];
                    $grandTotal    += $moved['total'];
                }

                if ($newSale->lines()->count() === 0) {
                    throw new RuntimeException('No valid split lines found.');
                }

                $newSale->update([
                    'subtotal'              => $subtotal,
                    'discount_amount'       => $discountTotal,
                    'tax_amount'            => $taxTotal,
                    'grand_total'           => $grandTotal,
                    // BUG-048 FIX: recalculate service charge proportionally for the split portion.
                    // Pro-rate based on split subtotal vs original held sale subtotal.
                    'service_charge_amount' => (function () use ($salesOrder, $subtotal) {
                        $origSubtotal = (float) $salesOrder->subtotal;
                        $origSC       = (float) $salesOrder->service_charge_amount;
                        if ($origSubtotal <= 0 || $origSC <= 0) {
                            return 0;
                        }
                        return round($origSC * ($subtotal / $origSubtotal), 2);
                    })(),
                ]);

                // Recalculate grand_total to include split service charge.
                $splitSC     = (float) $newSale->fresh()->service_charge_amount;
                $grandTotal += $splitSC;
                $newSale->update(['grand_total' => $grandTotal]);

                $this->recalculateHeldSale($salesOrder);

                return $newSale->fresh();
            });
        } catch (RuntimeException $e) {
            return back()->withErrors(['split' => $e->getMessage()])->withInput();
        }

        // Back to the POS on the same table so the cashier can select and pay each held
        // order individually. Recall the remaining original if it still has items, else
        // the new split order. A fresh POS load also means no stale cart can overwrite it.
        $salesOrder->refresh();
        $recallId  = $salesOrder->status === 'held' ? $salesOrder->id : $splitSale->id;
        $sessionId = $splitSale->restaurant_table_session_id;
        $target = url('/pos?held_sale_id=' . $recallId
            . ($sessionId ? '&table_session_id=' . $sessionId : '')
            . '&mode=dine_in&branch_id=' . $splitSale->branch_id);

        session()->flash('status', 'Split into held order ' . $splitSale->sale_no . '. Pay each order from the POS.');

        // The split form is loaded inside an IFRAME in the POS "Split Bill" modal, so a plain
        // redirect would just reload the POS inside that iframe (leaving the parent POS stale).
        // Break OUT to the top window so the whole POS reloads to the fresh post-split state and
        // the modal closes. When the page is opened directly, window.top === self, so it still
        // just navigates normally.
        $encodedTarget = json_encode($target, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

        return response(
            '<!doctype html><meta charset="utf-8"><script>window.top.location.href=' . $encodedTarget . ';</script>'
            . 'Split complete — returning to the POS…'
        );
    }

    /**
     * Move $splitQty of a held line to the new bill (same price, its share of discount / tax / kitchen-sent),
     * and shrink — or remove — what stays. DEAL-WHOLE-SPLIT-1: a deal's item passes its new deal line as $parentId,
     * so it stays linked to its deal on the new bill.
     *
     * @return array{0: array{subtotal: float, discount: float, tax: float, total: float}, 1: SalesOrderLine}
     */
    private function moveLine(SalesOrder $newSale, SalesOrderLine $heldLine, float $splitQty, float $ratio, ?int $parentId): array
    {
        $availableQty   = (float) $heldLine->quantity;
        $splitDiscount  = round((float) $heldLine->discount_amount * $ratio, 2);
        $splitTax       = round((float) $heldLine->tax_amount * $ratio, 2);
        $splitSubtotal  = round($splitQty * (float) $heldLine->unit_price, 2);
        $splitLineTotal = max($splitSubtotal - $splitDiscount + $splitTax, 0);

        $newLine = $newSale->lines()->make([
            'product_id'         => $heldLine->product_id,
            'product_variant_id' => $heldLine->product_variant_id,
            'product_name'       => $heldLine->product_name,
            'variant_name'       => $heldLine->variant_name,
            'quantity'           => $splitQty,
            'unit_price'         => $heldLine->unit_price,
            'unit_cost'          => 0,
            'cost_total'         => 0,
            'discount_amount'    => $splitDiscount,
            'tax_amount'         => $splitTax,
            'line_total'         => $splitLineTotal,
            // BUG-047 FIX: copy modifiers so modifier stock is consumed on finalize.
            'modifiers'          => $heldLine->modifiers ?? [],
            'unit_code'          => $heldLine->unit_code,
            'line_kind'          => $heldLine->line_kind ?? 'standard',
            'combo_id'           => $heldLine->combo_id,
            'kitchen_note'       => $heldLine->kitchen_note,
            // The split portion was already sent to the kitchen as part of the
            // original order, so mark it sent — paying it later must not re-KOT it
            // or trip the "cancellation required" guard.
            'kot_sent'           => (float) $heldLine->kot_sent_quantity > 0,
            'kot_sent_quantity'  => min((float) $heldLine->kot_sent_quantity, $splitQty),
            // MEDICAL-COUNTER-1: a pack line splits in its own packs; its tablets follow.
            'pack_unit_id'       => $heldLine->pack_unit_id,
            'pack_factor'        => $heldLine->pack_factor,
        ] + \App\Support\CounterPacks::sizeColumns('sales_order_lines', $heldLine->pack_size ?? null) + [
            'base_quantity'      => \App\Support\CounterPacks::sizeOf($heldLine) > 0 ? round($splitQty * \App\Support\CounterPacks::sizeOf($heldLine), 3) : null,
            'inventory_batch_id' => $heldLine->inventory_batch_id,
        ] + ($parentId ? ['parent_sales_order_line_id' => $parentId] : []));
        // DEAL-SPLIT-REPORT-1: named only when it has a value (a switch-off tenant never names the column).
        if ($heldLine->deal_share !== null) {
            $newLine->forceFill(['deal_share' => $heldLine->deal_share]);
        }
        $newLine->save();

        $remainingQty = round($availableQty - $splitQty, 6);

        if ($remainingQty <= 0.0001) {
            $heldLine->delete();
        } else {
            $remainingRatio = $remainingQty / $availableQty;
            $heldLine->update([
                'quantity'        => $remainingQty,
                'discount_amount' => round((float) $heldLine->discount_amount * $remainingRatio, 2),
                'tax_amount'      => round((float) $heldLine->tax_amount * $remainingRatio, 2),
                'line_total'      => round((float) $heldLine->line_total * $remainingRatio, 2),
                // BUGFIX: the split portion is billed on the new paid sale, so the
                // remainder's kitchen-sent quantity must not exceed what's left.
                // Without this, kot_sent_quantity > quantity and paying the remainder
                // is blocked by a spurious "cancellation required" guard.
                'kot_sent_quantity' => min((float) $heldLine->kot_sent_quantity, $remainingQty),
                'base_quantity'     => \App\Support\CounterPacks::sizeOf($heldLine) > 0 ? round($remainingQty * \App\Support\CounterPacks::sizeOf($heldLine), 3) : $heldLine->base_quantity,
            ]);
        }

        return [['subtotal' => $splitSubtotal, 'discount' => $splitDiscount, 'tax' => $splitTax, 'total' => $splitLineTotal], $newLine];
    }

    private function recalculateHeldSale(SalesOrder $salesOrder): void
    {
        $salesOrder->refresh()->load('lines');

        if ($salesOrder->lines->isEmpty()) {
            $salesOrder->update([
                'subtotal'        => 0,
                'discount_amount' => 0,
                'tax_amount'      => 0,
                'grand_total'     => 0,
                'status'          => 'cancelled',
            ]);

            return;
        }

        $subtotal = 0;
        $discount = 0;
        $tax      = 0;
        $total    = 0;

        foreach ($salesOrder->lines as $line) {
            $subtotal += (float) $line->quantity * (float) $line->unit_price;
            $discount += (float) $line->discount_amount;
            $tax      += (float) $line->tax_amount;
            $total    += (float) $line->line_total;
        }

        $salesOrder->update([
            'subtotal'        => $subtotal,
            'discount_amount' => $discount,
            'tax_amount'      => $tax,
            'grand_total'     => $total,
        ]);
    }
}
