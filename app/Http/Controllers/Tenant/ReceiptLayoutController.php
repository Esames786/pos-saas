<?php

namespace App\Http\Controllers\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Tenant\Branch;
use App\Models\Tenant\ReceiptLayoutSetting;
use App\Models\Tenant\SalesOrder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ReceiptLayoutController extends Controller
{
    public function index(Request $request)
    {
        $selectedBranchId = $request->input('branch_id');

        $query = ReceiptLayoutSetting::with('branch')->orderBy('branch_id')->orderBy('document_type');

        if ($selectedBranchId) {
            $query->where('branch_id', $selectedBranchId);
        }

        $layouts  = $query->get();
        $branches = Branch::where('status', 'active')->orderBy('name')->get();

        return view('tenant.printing.layouts.index', compact('layouts', 'branches', 'selectedBranchId'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'branch_id'              => ['required', 'exists:branches,id'],
            'document_type'          => ['required', Rule::in(ReceiptLayoutSetting::CONFIGURABLE_DOCUMENT_TYPES)],
            'paper_size'             => ['required', Rule::in(['58mm', '80mm', 'A4'])],
            'logo'                   => ['nullable', 'image', 'max:1024'],
            'show_logo'              => ['nullable', 'boolean'],
            'show_branch_name'       => ['nullable', 'boolean'],
            'show_branch_address'    => ['nullable', 'boolean'],
            'show_branch_phone'      => ['nullable', 'boolean'],
            'show_tax_number'        => ['nullable', 'boolean'],
            'show_cashier_name'      => ['nullable', 'boolean'],
            'show_customer_name'     => ['nullable', 'boolean'],
            'show_table_info'        => ['nullable', 'boolean'],
            'show_order_no'          => ['nullable', 'boolean'],
            'show_order_time'        => ['nullable', 'boolean'],
            'show_updated_time'      => ['nullable', 'boolean'],
            'show_print_time'        => ['nullable', 'boolean'],
            'show_item_codes'        => ['nullable', 'boolean'],
            'show_payment_breakdown' => ['nullable', 'boolean'],
            'show_bingoo_branding'   => ['nullable', 'boolean'],
            'show_delivery_details'  => ['nullable', 'boolean'],
            'show_vehicle_number'    => ['nullable', 'boolean'],
            'show_order_type'        => ['nullable', 'boolean'],
            'show_column_dividers'   => ['nullable', 'boolean'],
            'show_category_header'   => ['nullable', 'boolean'],
            'show_heading_stars'     => ['nullable', 'boolean'],
            'show_bill_barcode'      => ['nullable', 'boolean'],
            'show_order_note'        => ['nullable', 'boolean'],
            'show_deal_as_heading'   => ['nullable', 'boolean'],
            'show_cancel_cross'      => ['nullable', 'boolean'],
            'show_day_no'            => ['nullable', 'boolean'],
            'show_item_note'         => ['nullable', 'boolean'],
            'header_text'            => ['nullable', 'string', 'max:500'],
            'footer_text'            => ['nullable', 'string', 'max:500'],
            'font_size'              => ['required', 'integer', 'min:8', 'max:24'],
            'kot_font_size'          => ['required', 'integer', 'min:8', 'max:24'],
            'item_font_size'         => ['nullable', 'integer', 'min:8', 'max:24'],
            'time_font_size'         => ['nullable', 'integer', 'min:8', 'max:24'],
            'customer_font_size'     => ['nullable', 'integer', 'min:8', 'max:24'],
            'order_type_font_size'   => ['nullable', 'integer', 'min:8', 'max:24'],
            'table_font_size'        => ['nullable', 'integer', 'min:8', 'max:24'],
            'is_active'              => ['nullable', 'boolean'],
        ]);

        $logoPath = null;
        if ($request->hasFile('logo')) {
            $logoPath = $request->file('logo')->store('printing/logos', 'public');
        }

        $boolFields = [...ReceiptLayoutSetting::TOGGLE_FIELDS, 'is_active'];

        foreach ($boolFields as $f) {
            $data[$f] = !empty($data[$f]);
        }

        $updateData = collect($data)->except(['logo'])->toArray();
        if ($logoPath) {
            $updateData['logo_path'] = $logoPath;
        }

        // RECEIPT-CUSTOMER-SIZE-1 / KOT-CANCEL-CROSS-1 / ORDER-DAY-NO-1 / ITEM-NOTE-1 — a blank size box or an unticked newer switch is
        // written only when it clears a saved value. Every save posts the boxes of the OTHER documents
        // blank (and the switches unticked), so without this each save would name the newer columns —
        // and a save in the deploy's pull → migrate second would fail outright. An unset key leaves the
        // row's value (or the column default) exactly as it is.
        // (Blank arrives as null through the web middleware, as '' when the controller is called directly.)
        $saved = null;
        $savedRead = false;
        foreach (['customer_font_size', 'order_type_font_size', 'table_font_size', 'show_cancel_cross', 'show_day_no', 'show_item_note'] as $column) {
            if (! array_key_exists($column, $updateData) || ! in_array($updateData[$column], [null, '', false], true)) {
                continue;
            }
            if (! $savedRead) {
                $saved = ReceiptLayoutSetting::where('branch_id', $data['branch_id'])
                    ->where('document_type', $data['document_type'])->first();
                $savedRead = true;
            }
            if (empty($saved?->{$column})) {
                unset($updateData[$column]);
            } else {
                $updateData[$column] = in_array($column, ['show_cancel_cross', 'show_day_no', 'show_item_note'], true) ? false : null;
            }
        }

        ReceiptLayoutSetting::updateOrCreate(
            ['branch_id' => $data['branch_id'], 'document_type' => $data['document_type']],
            $updateData
        );

        return back()->with('status', 'Layout settings saved.');
    }

    public function preview(Request $request, ReceiptLayoutSetting $receiptLayoutSetting)
    {
        $base = $receiptLayoutSetting->load('branch');

        // Allow live override from query params (real-time preview)
        $boolFields = ReceiptLayoutSetting::TOGGLE_FIELDS;

        // Build a live layout object from request params (or fall back to saved values)
        $layout = (object) [
            'branch'                  => $base->branch,
            'branch_id'               => $base->branch_id,
            'document_type'           => $base->document_type,
            'paper_size'              => $request->input('paper_size',   $base->paper_size),
            'font_size'               => (int) $request->input('font_size',    $base->font_size ?? 12),
            'kot_font_size'           => (int) $request->input('kot_font_size', $base->kot_font_size ?? 14),
            'item_font_size'          => $request->filled('item_font_size') ? (int) $request->input('item_font_size') : $base->item_font_size,
            'time_font_size'          => $request->filled('time_font_size') ? (int) $request->input('time_font_size') : $base->time_font_size,
            // RECEIPT-CUSTOMER-SIZE-1: the screen always sends this box, blank included — so clearing it
            // previews today's bill instead of falling back to the saved size.
            'customer_font_size'      => $request->has('customer_font_size')
                ? ($request->filled('customer_font_size') ? (int) $request->input('customer_font_size') : null)
                : $base->customer_font_size,
            // KOT-CANCEL-CROSS-1: the KOT's order type and TABLE lines — always sent, blank included, like the box above.
            'order_type_font_size'    => $request->has('order_type_font_size')
                ? ($request->filled('order_type_font_size') ? (int) $request->input('order_type_font_size') : null)
                : $base->order_type_font_size,
            'table_font_size'         => $request->has('table_font_size')
                ? ($request->filled('table_font_size') ? (int) $request->input('table_font_size') : null)
                : $base->table_font_size,
            'logo_path'               => $base->logo_path,
            'header_text'             => $request->input('header_text',  $base->header_text),
            'footer_text'             => $request->input('footer_text',  $base->footer_text),
            'is_active'               => true,
        ];

        foreach ($boolFields as $f) {
            $layout->{$f} = $request->has($f)
                ? filter_var($request->input($f), FILTER_VALIDATE_BOOLEAN)
                : (bool) $base->{$f};
        }

        // Use most recent real paid sale, else fake
        $salesOrder = SalesOrder::with([
                'lines', 'branch', 'payments.method',
                'restaurantTable.floor', 'restaurantWaiter', 'createdBy',
                'deliveryChannel', 'deliveryRider',
            ])
            ->where('branch_id', $base->branch_id)
            ->where('status', 'paid')
            ->latest('sale_date')
            ->first() ?? $this->fakeSalesOrder($base->branch);

        // KOT-DEAL-HEADING-1: the deal switch needs a sale that HAS a deal, or switching it on shows
        // nothing and the switch looks dead — borrow the latest paid sale with one, exactly as the
        // Delivery Details toggle borrows a delivery below. No deal sold yet = the latest sale stays.
        if ($base->document_type === 'kot' && ($layout->show_deal_as_heading ?? false)
            && ! collect($salesOrder->lines ?? [])->contains(fn ($l) => ($l->line_kind ?? 'standard') === 'combo_header')) {
            $salesOrder = SalesOrder::with([
                    'lines', 'branch', 'payments.method',
                    'restaurantTable.floor', 'restaurantWaiter', 'createdBy',
                    'deliveryChannel', 'deliveryRider',
                ])
                ->where('branch_id', $base->branch_id)
                ->where('status', 'paid')
                ->whereHas('lines', fn ($q) => $q->where('line_kind', 'combo_header'))
                ->latest('sale_date')
                ->first() ?? $salesOrder;
        }

        // The Delivery Details toggle needs a sale that HAS delivery data, or switching it on
        // shows nothing and the switch looks dead. When the latest sale is not a delivery,
        // borrow the most recent one that is; the sample values are a last resort (in-memory
        // only — nothing is saved).
        if ($base->document_type === 'receipt' && $layout->show_delivery_details && empty($salesOrder->delivery_address)) {
            $deliverySale = SalesOrder::with([
                    'lines', 'branch', 'payments.method',
                    'restaurantTable.floor', 'restaurantWaiter', 'createdBy',
                    'deliveryChannel', 'deliveryRider',
                ])
                ->where('branch_id', $base->branch_id)
                ->where('status', 'paid')
                ->where('order_type', 'delivery')
                ->whereNotNull('delivery_address')
                ->latest('sale_date')
                ->first();

            if ($deliverySale) {
                $salesOrder = $deliverySale;
            } elseif ($salesOrder instanceof SalesOrder) {
                $salesOrder->delivery_address = 'Sample: Flat BX-01, Block 13, Gulistan-e-Johar';
            }
        }

        // ORDER-DAY-NO-1: an order made before this change has no number of the day — with the switch on, the preview
        // shows a sample one (in memory only, never saved), or ticking it would change nothing on screen.
        if (($layout->show_day_no ?? false) && blank($salesOrder->day_no ?? null)) {
            $salesOrder->day_no = (\App\Services\Sales\OrderDayNumberService::PREFIXES[(string) ($salesOrder->order_type ?? '')] ?? 'DI') . '-129';
        }

        // ITEM-NOTE-1: an order with no typed instruction shows a sample one on its first item when the switch is on
        // (in memory only, never saved), or ticking it would change nothing on screen.
        if (($layout->show_item_note ?? false) === true
            && ! collect($salesOrder->lines ?? [])->contains(fn ($l) => filled($l->kitchen_note ?? null))) {
            $first = collect($salesOrder->lines ?? [])->first(fn ($l) => ($l->line_kind ?? 'standard') === 'standard');
            if ($first) {
                $first->kitchen_note = 'Less spicy, no onion (sample)';
            }
        }

        $view = match ($base->document_type) {
            'kot' => 'tenant.printing.documents.kot',
            'reminder' => 'tenant.printing.documents.reminder',
            default => 'tenant.printing.documents.receipt',
        };

        if ($base->document_type === 'reminder') {
            return view($view, [
                'layout' => $layout,
                'job' => null,
                'reminder' => $this->fakeReminder($salesOrder),
            ]);
        }

        // Layout ka preview kisi ASLI print job ki nakal nahi — wo settings dikhata hai. Phir bhi
        // job ki kunji dena zaroori hai: blade ise parhta hai, aur na dene par safha 500 ho jata
        // hai. Blade apni taraf se bhi mehfooz hai; do taraf se band, taake phir na tootay.
        return view($view, [
            'salesOrder'     => $salesOrder,
            'layout'         => $layout,
            'job'            => null,
            'kotLines'       => $salesOrder->lines ?? collect(),
            'lineQuantities' => collect(),
            'isReprint'      => true,
            // KOT-CANCEL-CROSS-1: the cancel switch only changes a CANCEL ticket, so with it on the KOT preview
            // shows one — otherwise ticking it would change nothing on screen and the switch would look dead
            // (the same reason the deal switch borrows a sale with a deal above).
            'eventType'      => ($base->document_type === 'kot' && ($layout->show_cancel_cross ?? false)) ? 'cancel' : 'normal',
            'sequenceNo'     => ($base->document_type === 'kot' && ($layout->show_cancel_cross ?? false)) ? 2 : 1,
            // COMBO-KOT-DEAL-NAME-1 / KOT-DEAL-HEADING-1: the deal names, so the preview shows a deal
            // the way the paper does — before, the preview never named a deal at all.
            'comboNames'     => ($ids = collect($salesOrder->lines ?? [])->pluck('combo_id')->filter()->unique()->values())->isEmpty()
                ? collect()
                : \Illuminate\Support\Facades\DB::connection('tenant')->table('combos')->whereIn('id', $ids->all())->pluck('name', 'id'),
        ]);
    }

    private function fakeReminder(object $salesOrder): array
    {
        return [
            'heading' => 'UPDATED ORDER',
            'revision' => 2,
            'copy_no' => 1,
            'sale_no' => $salesOrder->sale_no,
            'day_no' => $salesOrder->day_no ?? null,
            'order_type' => $salesOrder->order_type,
            'table' => $salesOrder->restaurantTable?->table_no,
            'waiter' => $salesOrder->restaurantWaiter?->name,
            'cashier' => $salesOrder->createdBy?->name,
            'customer' => $salesOrder->customer_name,
            'order_time' => optional($salesOrder->sale_date)->toIso8601String(),
            'updated_time' => now()->toIso8601String(),
            'generated_at' => now()->toIso8601String(),
            'lines' => collect($salesOrder->lines)->values()->map(fn ($line, $index) => [
                'line_id' => (int) ($line->id ?? $index + 1),
                'parent_line_id' => null,
                'line_kind' => 'standard',
                'product_name' => $line->product_name,
                'variant_name' => $line->variant_name,
                'unit_code' => $line->unit_code,
                'quantity' => (float) $line->quantity,
                'round_delta' => $index === 2 ? (float) $line->quantity : 0,
                'modifiers' => [],
                'kitchen_note' => $line->kitchen_note,
            ])->all(),
        ];
    }

    private function fakeSalesOrder($branch): object
    {
        $items = [
            ['name' => 'Loose Basmati Rice', 'qty' => 2.500, 'unit' => 'KG', 'price' => 280.00],
            ['name' => 'Chicken Karahi (Half)', 'qty' => 1.000, 'unit' => 'PCS', 'price' => 950.00],
            ['name' => 'Coca Cola 500ml', 'qty' => 3.000, 'unit' => 'PCS', 'price' => 60.00],
        ];

        $lines = collect($items)->map(function ($item) {
            return (object) [
                'product_name' => $item['name'],
                'variant_name' => $item['name'],
                'quantity'     => $item['qty'],
                'unit_code'    => $item['unit'],
                'unit_price'   => $item['price'],
                'line_total'   => $item['qty'] * $item['price'],
                'discount_amount' => 0,
                'tax_amount'   => 0,
                'kitchen_note' => null,
                'kot_sent'     => true,
                'id'           => rand(100, 999),
            ];
        });

        $subtotal = $lines->sum('line_total');
        $svcCharge = round($subtotal * 0.05, 2);

        return (object) [
            'sale_no'               => 'PREVIEW-001',
            'order_no'              => 'PREVIEW-001',
            // BILL-BARCODE-1: a sample, so the "bill barcode" switch shows something in the preview
            'bill_code'             => 'BL12345',
            'sale_date'             => now(),
            'order_type'            => 'quick_sale',
            'branch'                => $branch,
            'branch_id'             => $branch?->id,
            'lines'                 => $lines,
            'payments'              => collect([(object)[
                'amount'  => $subtotal + $svcCharge,
                'method'  => (object)['name' => 'Cash'],
                'payment_method' => 'cash',
            ]]),
            'subtotal'              => $subtotal,
            'discount_amount'       => 0,
            'tax_amount'            => 0,
            'service_charge_amount' => $svcCharge,
            'tip_amount'            => 0,
            'grand_total'           => $subtotal + $svcCharge,
            'paid_amount'           => $subtotal + $svcCharge,
            'change_amount'         => 0,
            'customer_name'         => 'Sample Customer',
            'customer_phone'        => '0300-0000000',
            'customer'              => null,
            'notes'                 => null,
            'restaurantTable'       => null,
            'restaurantTableSession'=> null,
            'restaurantWaiter'      => null,
            // Delivery sample data, so the Delivery Details / Vehicle toggles have something to
            // show the moment they are switched on — a toggle whose sample sale has nothing to
            // display looks broken even when it works.
            'delivery_address'      => 'Sample: Flat BX-01, Block 13, Gulistan-e-Johar',
            'deliveryChannel'       => (object) ['name' => 'Own Delivery'],
            'deliveryRider'         => (object) ['name' => 'Sample Rider', 'phone' => '0300-1111111'],
            'vehicle_number'        => 'ABC-123',
            'shift'                 => null,
            'created_by_user_id'    => null,
            'createdBy'             => (object)['name' => 'Demo Cashier'],
        ];
    }
}
