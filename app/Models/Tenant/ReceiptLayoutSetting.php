<?php

namespace App\Models\Tenant;

use Illuminate\Database\Eloquent\Model;

class ReceiptLayoutSetting extends Model
{
    public const CONFIGURABLE_DOCUMENT_TYPES = ['receipt', 'kot', 'reminder'];

    /**
     * Every show/hide switch, in ONE place.
     *
     * The edit modal, its live-preview URL, the save handler and the preview controller each
     * carried their own hardcoded copy of this list. When four new columns were added, the
     * modal's copy was not updated — so those toggles always displayed OFF regardless of what was
     * saved, the live preview rendered them hidden, and (worst) saving ANY other change posted
     * the falsely-unchecked boxes and silently wiped the stored values to false. Everything now
     * derives from this constant, so a new column is either everywhere or a loud test failure.
     */
    public const TOGGLE_FIELDS = [
        'show_logo', 'show_branch_name', 'show_branch_address', 'show_branch_phone',
        'show_tax_number', 'show_cashier_name', 'show_customer_name', 'show_table_info',
        'show_order_no', 'show_order_time', 'show_updated_time', 'show_print_time',
        'show_item_codes', 'show_payment_breakdown', 'show_bingoo_branding',
        'show_delivery_details', 'show_vehicle_number', 'show_order_type',
        'show_column_dividers', 'show_category_header', 'show_heading_stars',
        // BILL-BARCODE-1: the bill number as a big barcode (default OFF)
        'show_bill_barcode',
        // KOT-ORDER-NOTE-1: the order note on the KOT (default ON)
        'show_order_note',
        // KOT-DEAL-HEADING-1: a deal prints its name once, its items under it (default OFF)
        'show_deal_as_heading',
        // KOT-CANCEL-CROSS-1: a cancel ticket's heading reads "XX CANCEL KOT #n XX", at least double size (default OFF)
        'show_cancel_cross',
        // ORDER-DAY-NO-1: the order number of the day (DI-129), big, on the bill / every KOT / the reminder (default OFF)
        'show_day_no',
    ];

    public const SUPPORTED_DOCUMENT_TYPES = ['receipt', 'kot', 'reminder'];

    protected $connection = 'tenant';

    protected $fillable = [
        'branch_id', 'document_type', 'paper_size', 'logo_path',
        'show_logo', 'show_branch_name', 'show_branch_address',
        'show_branch_phone', 'show_tax_number', 'show_cashier_name',
        'show_customer_name', 'show_table_info', 'show_order_no',
        'show_order_time', 'show_updated_time', 'show_print_time',
        'show_item_codes', 'show_payment_breakdown', 'show_bingoo_branding',
        'show_delivery_details', 'show_vehicle_number', 'show_order_type',
        'show_column_dividers', 'show_category_header', 'show_heading_stars',
        'show_bill_barcode', 'show_order_note', 'show_deal_as_heading', 'show_cancel_cross', 'show_day_no',
        'header_text', 'footer_text', 'font_size', 'kot_font_size',
        'item_font_size', 'time_font_size', 'customer_font_size',
        'order_type_font_size', 'table_font_size', 'is_active',
    ];

    protected function casts(): array
    {
        return [
            'show_logo'               => 'boolean',
            'show_branch_name'        => 'boolean',
            'show_branch_address'     => 'boolean',
            'show_branch_phone'       => 'boolean',
            'show_tax_number'         => 'boolean',
            'show_cashier_name'       => 'boolean',
            'show_customer_name'      => 'boolean',
            'show_table_info'         => 'boolean',
            'show_order_no'           => 'boolean',
            'show_order_time'         => 'boolean',
            'show_updated_time'       => 'boolean',
            'show_print_time'         => 'boolean',
            'show_item_codes'         => 'boolean',
            'show_payment_breakdown'  => 'boolean',
            'show_bingoo_branding'    => 'boolean',
            'show_delivery_details'   => 'boolean',
            'show_vehicle_number'     => 'boolean',
            'show_order_type'         => 'boolean',
            'show_column_dividers'    => 'boolean',
            'show_category_header'    => 'boolean',
            'show_heading_stars'      => 'boolean',
            'show_bill_barcode'       => 'boolean',
            'show_order_note'         => 'boolean',
            'show_deal_as_heading'    => 'boolean',
            'show_cancel_cross'       => 'boolean',
            'show_day_no'             => 'boolean',
            'is_active'               => 'boolean',
            'font_size'               => 'integer',
            'kot_font_size'           => 'integer',
            'item_font_size'          => 'integer',
            'time_font_size'          => 'integer',
            // RECEIPT-CUSTOMER-SIZE-1: the bill's Customer / Phone / Deliver to lines. NULL = normal, as before.
            'customer_font_size'      => 'integer',
            // KOT-CANCEL-CROSS-1: the KOT's order type line and TABLE line. NULL = the KOT font, as before.
            'order_type_font_size'    => 'integer',
            'table_font_size'         => 'integer',
        ];
    }

    public function branch()
    {
        return $this->belongsTo(Branch::class);
    }
}
