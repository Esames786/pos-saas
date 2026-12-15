<?php

namespace App\Services\Printing;

use App\Models\Tenant\Branch;
use App\Models\Tenant\PrintJob;
use App\Models\Tenant\SalesOrder;
use App\Support\TenantClock;
use App\Support\QtyMix;
use App\Support\SalesBridge;
use App\Support\ThermalLayout;

class EscPosPayloadService
{
    /**
     * ESC/POS "feed and partial cut" (GS V B 0). Raw port-9100 printing bypasses the Windows
     * driver, so the printer's "auto cut" driver setting never applies — the cut must be a byte
     * command inside the payload (Black Copper / Epson-compatible; harmless on printers
     * without a cutter).
     */
    private const CUT = "\x1D\x56\x42\x00";

    /** ESC E n — emphasised (bold) on/off. */
    private const BOLD_ON  = "\x1B\x45\x01";
    private const BOLD_OFF = "\x1B\x45\x00";

    /**
     * ESC - n — underline on/off, one dot thick.
     *
     * A full-width rule fences a block; an underline names one thing, and it is exactly as wide as
     * the name it sits under. A category head needs the second, or on a roll where every entry is
     * already fenced by a rule it reads as one more item.
     */
    private const UNDERLINE_ON  = "\x1B\x2D\x01";
    private const UNDERLINE_OFF = "\x1B\x2D\x00";

    /**
     * GS ! n — character size. The low nibble is height-1, the high nibble is width-1, so
     * 0x00 is normal, 0x11 is double both, 0x22 is triple both.
     */
    private const SIZE_NORMAL = "\x1D\x21\x00";

    /** Characters a line holds at normal width. Halves at double width, thirds at triple. */
    private const COLS_80MM = 42;

    /**
     * THE LAYOUT SCREEN'S FONT SIZE NOW REACHES THE PRINTER.
     *
     * font_size / kot_font_size were CSS pixels for the browser preview and nothing else — the
     * ESC/POS payload emitted no size or emphasis bytes at all, so every ticket printed at Font A
     * single size no matter what the setting said. Khatri's kitchen could not read the tickets and
     * changing the setting appeared to do nothing, because for the thermal printer it did.
     *
     * The px value now selects a printer scale. The bands start scaling ABOVE the seeded defaults
     * (receipt 12, KOT 14), so no existing tenant's output changes until someone raises the value.
     */
    private function scaleFor(?int $px): array
    {
        return match (true) {
            $px === null || $px <= 14 => ['w' => 1, 'h' => 1],
            $px <= 17                 => ['w' => 1, 'h' => 2],   // twice as tall, full 42 columns
            $px <= 20                 => ['w' => 2, 'h' => 2],   // twice as tall AND wide, 21 columns
            default                   => ['w' => 3, 'h' => 3],   // 14 columns
        };
    }

    /** GS ! byte for a width/height multiplier pair (1-8 each). */
    private function sizeCommand(int $w, int $h): string
    {
        $n = ((max(1, min(8, $w)) - 1) << 4) | (max(1, min(8, $h)) - 1);

        return "\x1D\x21" . chr($n);
    }

    /**
     * Emit text at a scale, wrapping to the width that scale actually leaves.
     *
     * Wrapping is the whole point: at double width the printer only fits 21 characters, and it
     * does NOT wrap for you — it prints the overflow on the next line mid-word, or drops it,
     * depending on the model. A ticket that reads "BEEF CHANGEZI PULAO S" with the rest missing
     * is worse than a small one.
     */
    private function scaled(string $text, array $scale, bool $bold = false, bool $center = false, int $baseWidth = self::COLS_80MM): string
    {
        $width = max((int) floor($baseWidth / max(1, $scale['w'])), 8);
        $lines = [];

        // Not /\R/: without the u flag \R also takes the byte 0x85 as a line break, and 0x85 is the
        // second byte of the Urdu letter م, so an Urdu customer name lost half a letter (15 Dec).
        foreach (preg_split('/\r\n|[\n\x0B\x0C\r]/', $text) as $paragraph) {
            $wrapped = $this->wrap(trim($paragraph), $width);
            foreach (explode("\n", $wrapped) as $line) {
                $lines[] = $center ? $this->center($line, $width) : $line;
            }
        }

        $body = implode("\n", $lines) . "\n";

        // Always return to normal + bold off, so one scaled block can never leak into the next.
        return $this->sizeCommand($scale['w'], $scale['h'])
            . ($bold ? self::BOLD_ON : '')
            . $body
            . ($bold ? self::BOLD_OFF : '')
            . self::SIZE_NORMAL;
    }

    /**
     * Emit ALREADY-LAID-OUT text at a scale — size + bold bytes only, no wrap and no trim.
     *
     * The column builders (itemColumns / qtyItemColumns) have already wrapped to the exact width
     * the scale leaves and set hanging indents. scaled() would trim those indents and re-wrap, so
     * pre-formatted column blocks come through here instead. The width the caller wrapped to must
     * be `floor(42 / scale['w'])`.
     */
    private function sized(string $text, array $scale, bool $bold = false): string
    {
        return $this->sizeCommand($scale['w'], $scale['h'])
            . ($bold ? self::BOLD_ON : '')
            . $text
            . ($bold ? self::BOLD_OFF : '')
            . self::SIZE_NORMAL;
    }

    /**
     * wordwrap() that never cuts a letter in half.
     *
     * PHP's wordwrap() counts BYTES. An Urdu letter is two bytes, so a long Urdu word (a customer
     * name from the website, a typed item instruction) could be cut in the middle of a letter. The
     * slip was then no longer valid UTF-8, MySQL refused to store it (1366 on print_jobs.raw_payload)
     * and the bill did not print. Plain ASCII goes straight to wordwrap(), so every English slip
     * keeps its exact bytes. Anything else: while wordwrap() runs, each different non-ASCII letter
     * stands in as one byte (0x80–0xFF), so it breaks and cuts at the same LETTER positions it uses
     * for English; then the letters are put back. The break string must be ASCII ("\n" + spaces).
     */
    private function wrap(string $text, int $width, string $break = "\n"): string
    {
        if (! preg_match('/[\x80-\xFF]/', $text)) {
            return wordwrap($text, $width, $break, true);
        }
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_scrub($text, 'UTF-8');
        }

        $to = [];
        $back = [];
        $packed = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            if (strlen($char) === 1) {
                $packed .= $char;
                continue;
            }
            if (! isset($to[$char])) {
                if (count($to) === 128) {
                    // Over 128 different letters in one paragraph: cut by letters, never inside one.
                    return implode($break, mb_str_split($text, max(1, $width), 'UTF-8'));
                }
                $byte = chr(0x80 + count($to));
                $to[$char] = $byte;
                $back[$byte] = $char;
            }
            $packed .= $to[$char];
        }

        return strtr(wordwrap($packed, $width, $break, true), $back);
    }

    /** Characters a line holds at the given scale (42 at normal width, 21 at double, 14 at triple). */
    private function scaledWidth(array $scale): int
    {
        return max((int) floor(self::COLS_80MM / max(1, $scale['w'])), 8);
    }

    /**
     * A sub-item line (variant / modifier / combo component / note) wrapped to the scale's width
     * with its leading indent kept on every wrapped line — so "+ Extra cheese and jalapenos" reads
     * as an indented continuation, not text that snapped back to the margin. Emitted, not returned
     * raw, so the caller just concatenates.
     */
    private function subRow(string $text, array $scale, bool $bold = false): string
    {
        preg_match('/^(\s*)/', $text, $m);
        $indent = $m[1];
        $width = max($this->scaledWidth($scale) - mb_strlen($indent), 6);

        $body = '';
        foreach (explode("\n", $this->wrap(ltrim($text), $width)) as $l) {
            $body .= $indent . $l . "\n";
        }

        return $this->sized($body, $scale, $bold);
    }

    /**
     * Unit suffix for a printed quantity. Piece units ("2 EA") are noise on a ticket — the number
     * alone is the count. Real measures (KG, LTR, GM…) still print so staff can weigh correctly.
     */
    private const PIECE_UNITS = ['EA', 'EACH', 'PC', 'PCS', 'PIECE', 'PIECES', 'NOS', 'NO', 'UNIT', 'UNITS', 'QTY'];

    private function unitSuffix(?string $unitCode): string
    {
        $code = trim((string) $unitCode);

        return ($code === '' || in_array(strtoupper($code), self::PIECE_UNITS, true)) ? '' : ' ' . $code;
    }

    /** Centered "BingooPos / Bingoopos.com" branding footer (per-layout toggle). */
    private function brandingFooter(): string
    {
        return $this->center('BingooPos') . "\n" . $this->center('Bingoopos.com') . "\n";
    }

    /**
     * ORDER-DAY-NO-1 — a client asked for the short "DI-129" their old software printed: the order's running number
     * for its type, restarting every morning. The order keeps its sale_no; this is an extra, printed only when the
     * layout switch is on (default OFF, so no ticket changes on deploy). Read null-safe like show_cancel_cross: a
     * layout row from before the migration has no such attribute and must print today's ticket.
     */
    private function dayNo(SalesOrder $sale, ?\App\Models\Tenant\ReceiptLayoutSetting $layout): ?string
    {
        $no = trim((string) ($sale->day_no ?? ''));

        return $no !== '' && $layout !== null && (bool) ($layout->show_day_no ?? false) ? $no : null;
    }

    /**
     * ITEM-NOTE-1 — the instruction a cashier typed on one item prints only where the layout's "Item instruction"
     * switch is on. Strict, like show_order_note: no layout row, no column or NULL = OFF (on 15 Dec 2026 no tenant
     * had a single noted line, so nothing that printed before disappears).
     */
    private function itemNoteOn(?\App\Models\Tenant\ReceiptLayoutSetting $layout): bool
    {
        return $layout !== null && ($layout->show_item_note ?? null) === true;
    }

    /** The branch's saved layout row for this document type (null = never configured). */
    private function layoutFor(?int $branchId, string $documentType): ?\App\Models\Tenant\ReceiptLayoutSetting
    {
        try {
            return \App\Models\Tenant\ReceiptLayoutSetting::where('document_type', $documentType)
                ->where(function ($q) use ($branchId) {
                    $q->whereNull('branch_id');
                    if ($branchId) {
                        $q->orWhere('branch_id', $branchId);
                    }
                })
                ->orderByDesc('branch_id')
                ->first();
        } catch (\Throwable) {
            return null; // payload-only rendering without a tenant DB bound
        }
    }

    /**
     * SHIFT-TIMEZONE-BUSINESS-DATE-1 (N): a printed ticket shows the store's local wall-clock time.
     * DB timestamps are UTC-canonical, so we render them in the branch business timezone. This is
     * a pure display concern — the ESC-POS engine and stored data are unchanged.
     */
    /**
     * SHIFT-TIMEZONE-BUSINESS-DATE-HARDEN-1: a printed/reprinted ticket must show the local time of
     * the ORIGINAL operational context, not the branch's current timezone. So we prefer the frozen
     * shift timezone, then a timezone snapshot carried in the print payload, then the branch's
     * current timezone, then the platform default. Immutable-first so changing a branch timezone
     * later never shifts the time on a historical receipt/reprint. DB-free (no currentBranch()).
     */
    private function printTz(?SalesOrder $sale, ?string $payloadTz = null): string
    {
        $clock = app(TenantClock::class);

        return $clock->normalize($sale?->shift?->timezone_name)
            ?? $clock->normalize($payloadTz)
            ?? $clock->normalize($sale?->branch?->timezone)
            ?? TenantClock::DEFAULT_TIMEZONE;
    }
    public function build(PrintJob $job): string
    {
        if ($job->reference_type !== 'sales_order') {
            return '';
        }

        if ($job->document_type === 'reminder') {
            return $this->buildReminder($job);
        }

        $sale = SalesOrder::with([
            'branch',
            'shift',
            'terminal',
            'customer',
            'createdBy',
            'restaurantTable',
            'restaurantWaiter',
            'lines',
            'payments.method',
        ])->find($job->reference_id);

        if (!$sale) {
            return '';
        }

        return match ($job->document_type) {
            'kot'                => $this->kot($sale, $job),
            'receipt', 'invoice' => $this->receipt($sale),
            default              => $this->receipt($sale),
        };
    }

    /** Render exclusively from the immutable job payload. */
    public function buildReminder(PrintJob $job): string
    {
        $payload = $job->payload ?? [];
        // Render reminder timestamps in the ORIGINAL operational timezone (frozen shift tz, then a
        // payload snapshot, then branch, then default). The lookup is guarded so pure-payload
        // rendering (no tenant DB bound) still works, defaulting the timezone.
        $sale = null;
        try {
            $sale = SalesOrder::with(['branch', 'shift'])->find($job->reference_id);
        } catch (\Throwable) {
            // no tenant DB context — fall back to the payload snapshot / default timezone
        }
        $tz = $this->printTz($sale, $payload['timezone'] ?? null);
        $revision = max((int) ($payload['revision'] ?? 1), 1);
        $copyNo = max((int) ($payload['copy_no'] ?? 1), 1);
        $eventType = (string) ($payload['event_type'] ?? 'order');
        $layout = $payload['layout'] ?? [];
        $header = trim((string) ($layout['header_text'] ?? ''));
        if ($header !== '') {
            $out = $this->center($header) . "\n";
        } else {
            $out = '';
        }
        // Same scale rule as the KOT — the reminder is read in the kitchen, not at the till.
        // Taken from the payload snapshot so a reprint months later still renders as it did.
        $big = $this->scaleFor(isset($layout['font_size']) ? (int) $layout['font_size'] : null);
        // Reminder item rows carry their own size + optional divider line, snapshotted with the job.
        $rowBig   = $this->scaleFor(isset($layout['item_font_size']) ? (int) $layout['item_font_size'] : (isset($layout['font_size']) ? (int) $layout['font_size'] : null));
        $dividers = (bool) ($layout['show_column_dividers'] ?? false);
        $rule = str_repeat('-', max((int) floor(self::COLS_80MM / max(1, $big['w'])), 8));

        $out .= $this->center('*** REMINDER ***') . "\n";
        $out .= $this->scaled((string) ($payload['heading'] ?? 'REMINDER'), $big, true, true);
        if (!in_array($eventType, ['cancelled_order', 'cancelled_updated_order'], true)) {
            $out .= $this->center('REVISION ' . $revision) . "\n";
        }
        if (!empty($payload['is_reprint'])) {
            $out .= $this->center('DUPLICATE ' . $copyNo) . "\n";
        }
        // PRINT-FORMAT-PARITY-1: order type leads the ticket (kitchen reads it first).
        $out .= $this->scaled('** ' . strtoupper(str_replace('_', ' ', (string) ($payload['order_type'] ?? 'SALE'))) . ' **', $big, true, true);
        // ORDER-DAY-NO-1: the order number of the day (DI-129) under the type, at least double size, as on the KOT.
        // From the job's own snapshot, so a reprint prints what the first copy printed.
        if ((bool) ($layout['show_day_no'] ?? false) && trim((string) ($payload['day_no'] ?? '')) !== '') {
            $out .= $this->scaled(trim((string) $payload['day_no']), ['w' => max($big['w'], 2), 'h' => max($big['h'], 2)], true, true);
        }
        if ($layout['show_order_no'] ?? true) {
            $out .= $this->center((string) ($payload['sale_no'] ?? '')) . "\n";
        }
        $out .= $rule . "\n";
        if (($layout['show_table_info'] ?? true) && !empty($payload['table'])) {
            $out .= $this->scaled('TABLE: ' . $payload['table'], $big, true);
        }
        if (($layout['show_table_info'] ?? true) && !empty($payload['waiter'])) {
            $out .= $this->scaled('WAITER: ' . strtoupper((string) $payload['waiter']), $big, true);
        }
        if (($layout['show_cashier_name'] ?? true) && !empty($payload['cashier'])) {
            $out .= 'CASHIER: ' . $payload['cashier'] . "\n";
        }
        if (($layout['show_customer_name'] ?? false) && !empty($payload['customer'])) {
            $out .= 'CUSTOMER: ' . $payload['customer'] . "\n";
        }
        if (!empty($payload['vehicle'])) {
            $out .= 'VEHICLE: ' . $payload['vehicle'] . "\n";
        }
        if (($layout['show_order_time'] ?? true) && !empty($payload['order_time'])) {
            $out .= 'ORDER: ' . $this->formatTimestamp($payload['order_time'], $tz) . "\n";
        }
        if (($layout['show_updated_time'] ?? true) && !empty($payload['updated_time'])) {
            $out .= 'UPDATED: ' . $this->formatTimestamp($payload['updated_time'], $tz) . "\n";
        }
        if (($layout['show_print_time'] ?? true) && !empty($payload['generated_at'])) {
            $out .= 'PRINT: ' . $this->formatTimestamp($payload['generated_at'], $tz) . "\n";
        }
        $out .= str_repeat('-', 42) . "\n";

        // Sub-detail is one step below the item: taller than normal so it reads, never double
        // width, so a modifier can never wrap into an unreadable stub.
        $sub = ['w' => 1, 'h' => $rowBig['h']];

        // Qty | Item column header (matches the KOT), then the items, at the row scale + dividers.
        $out .= $this->sized($this->qtyItemColumns('QTY', 'ITEM', $this->scaledWidth($rowBig), $dividers), $rowBig, true);
        $out .= $rule . "\n";

        if (!empty($payload['cancelled_lines'])) {
            $out .= $this->scaled('CANCELLED:', $big, true);
            foreach ($payload['cancelled_lines'] as $line) {
                $out .= $this->reminderLine($line, false, $rowBig, '', $dividers);
            }
            $out .= $rule . "\n";
            $out .= $this->scaled('REMAINING ORDER:', $big, true);
        }

        $lines = collect($payload['lines'] ?? []);
        $topLevel = $lines->filter(fn ($line) => empty($line['parent_line_id']));
        if ($topLevel->isEmpty()) {
            $out .= $this->scaled('NO REMAINING ITEMS', $big, true);
        }
        // REMINDER-DEAL-NAME-ONLY-1 — reminder par deal ka SIRF NAAM.
        //
        // Pehle har deal ke neeche us ke saare components chhapte thay:
        //
        //     1  CLASSIC PLATTER 3 (3 PERSONS)
        //        - 1 x ARABIC RICE
        //        - 1 x CHICKEN MALAI BOTI
        //        - 1 x BEEF SEEKH KEBAB          … aath satarein ek deal ke liye
        //
        // Maalik ne kaha ye tafseel reminder par nahi chahiye. Ye theek wohi faisla hai jo
        // RECEIPT par pehle se laga hua hai (COMBO-RECEIPT-NAME-ONLY, f191680): deal apne naam
        // se jaana jaye, us ke purze nahi. Ab do documents ka ikhtilaf bhi khatam hota hai.
        //
        // ⚠️ KOT par components QAAYAM hain aur rehne chahiyen — kitchen unhi se khana banati
        // hai. Reminder counter ka recap hai, kitchen ka parcha nahi. Is par apna guard hai.
        //
        // ⚠️ Component ke saath us ke modifiers aur kitchen note bhi jate hain (wo isi loop ke
        // andar thay). Ye maalik ke saamne rakha gaya tha. Top-level item ke modifiers aur note
        // neeche waale loop me hain aur QAAYAM hain.
        foreach ($topLevel as $line) {
            $out .= $this->reminderLine($line, $revision > 1, $rowBig, '', $dividers);
            foreach (($line['modifiers'] ?? []) as $modifier) {
                if (!empty($modifier['name'])) {
                    $out .= $this->subRow('  + ' . $modifier['name'], $sub);
                }
            }
            // ITEM-NOTE-1: the typed instruction only where the reminder layout switch is on (OFF / missing = none).
            if (!empty($line['kitchen_note']) && (bool) ($layout['show_item_note'] ?? false)) {
                $out .= $this->subRow('  NOTE: ' . $line['kitchen_note'], $sub, true);
            }
            $out .= $rule . "\n";   // separator after each reminder item, matching the KOT
        }

        $audit = collect($payload['cancellation_audit'] ?? [])->first();
        if ($audit) {
            $out .= str_repeat('-', 42) . "\n";
            if (!empty($audit['reason'])) { $out .= 'REASON: ' . $audit['reason'] . "\n"; }
            if (!empty($audit['requested_by'])) { $out .= 'REQUESTED BY: ' . $audit['requested_by'] . "\n"; }
            if (!empty($audit['approved_by'])) { $out .= 'APPROVED BY: ' . $audit['approved_by'] . "\n"; }
            if (!empty($audit['requested_at'])) { $out .= 'REQUESTED: ' . $this->formatTimestamp($audit['requested_at'], $tz) . "\n"; }
            if (!empty($audit['approved_at'])) { $out .= 'APPROVED: ' . $this->formatTimestamp($audit['approved_at'], $tz) . "\n"; }
        }
        if (!empty($payload['order_note'])) {
            $out .= str_repeat('-', 42) . "\nORDER NOTE:\n" . $payload['order_note'] . "\n";
        }

        $footer = trim((string) ($layout['footer_text'] ?? ''));
        if ($footer !== '') {
            $out .= str_repeat('-', 42) . "\n" . $this->center($footer) . "\n";
        }
        if ($layout['show_bingoo_branding'] ?? false) {
            $out .= $this->brandingFooter();
        }

        // SLIP-TOP-GAP-1 (16 Nov): ends like the KOT — last line, then the cut. The cut (GS V 66 0)
        // feeds the paper to the cutter by itself; the 3 blank lines that sat here only added ~1.2 cm
        // of empty paper under every reminder (owner's photo).
        return $out . str_repeat('-', 42) . "\n" . self::CUT;
    }

    /**
     * REPORT-SEND-TO-NETWORK-1 — render a Sales Report as ESC/POS bytes for the print agent. There
     * is no sale here: the caller (SalesReportCenterController) hands over the SalesReportEngine
     * output for the chosen sections plus meta, and this lays it out for 80/58mm paper. Money keeps
     * two decimals (a financial summary, unlike a customer receipt); the three-figure tables print a
     * NAME line then aligned Sold / Ret / Net rows, the only layout that fits ~42 columns.
     *
     * @param array{meta: array, sections: array<int,string>, overview?: array, orderTypes?: array,
     *   categories?: array, items?: iterable, categoryItems?: array, deals?: array, combos?: array,
     *   waiters?: array, cancellations?: array, cashBank?: array, bridge?: array} $r
     */
    public function buildReport(array $r): string
    {
        $cols   = ThermalLayout::columns($r['meta']['paper'] ?? '80mm');
        // THERMAL-ITEM-LAYOUT-1: money prints WHOLE on the roll, as the on-screen preview has always
        // printed it. Menu prices are whole rupees so nothing is lost, and the ".00" was costing
        // three characters in every one of the three columns — the very three that had to be found
        // before an item could be indented far enough to look like an item.
        $money  = fn ($v) => number_format((float) $v, 0);
        $num    = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, '.', ''), '0'), '.');
        // UNITS-PACKS F4: a figure that arrives as QtyMix::tag() carries its unit ("0.25 kg"); a total of kg and pieces
        // prints "mixed" in its narrow column and its parts on a line of their own beneath (see $figures).
        $qty    = fn ($v) => is_array($v) ? QtyMix::label($v['qty'], $v['mix'], $num, true) : $num($v);
        $sections = $r['sections'] ?? [];
        $has    = fn (string $s) => in_array($s, $sections, true);
        $rule   = str_repeat('-', $cols);

        // Column geometry, measured from the figures THIS report will actually print rather than
        // guessed — a guess is how the 58mm slip lost its Qty/Amt labels. See ThermalLayout.
        $samples = [];
        $collect = function ($d) use (&$samples, $money, $qty) {
            $get = fn ($k) => is_array($d) ? ($d[$k] ?? 0) : ($d->{$k} ?? 0);
            foreach (['sold', 'returned', 'net'] as $k) { $samples[] = $qty(QtyMix::tag($get($k . '_qty'), $get($k . '_mix') ?: null)); }
            foreach (['net', 'returns_amount', 'net_value', 'gross'] as $k) { $samples[] = $money($get($k)); }
        };
        foreach (($r['categories'] ?? []) as $root) {
            $collect($root);
            foreach (($root['children'] ?? []) as $child) { $collect($child); }
        }
        foreach (($r['items'] ?? []) as $row) { $collect($row); }
        foreach (($r['categoryItems'] ?? []) as $head) {
            $collect($head);
            foreach (($head['groups'] ?? []) as $g) {
                $collect($g);
                foreach (($g['items'] ?? []) as $i) { $collect($i); }
            }
        }
        foreach (($r['deals'] ?? []) as $row) { $collect($row); }

        // The TOTALS too — and this is the whole point of measuring rather than guessing. A column
        // sized to the widest ITEM is too narrow for the sum of them: the first draft printed
        // "0" and "14,460" with no gap between them, because 14,460 was longer than any single row
        // it was the total of.
        $sampleTotal = function ($rows) use (&$samples, $money, $qty) {
            $rows = collect($rows ?? []);
            if ($rows->isEmpty()) { return; }
            $sum = fn (string $f) => $rows->sum(fn ($x) => (float) (is_array($x) ? ($x[$f] ?? 0) : ($x->{$f} ?? 0)));
            foreach (['sold', 'returned', 'net'] as $f) { $samples[] = $qty(QtyMix::tag($sum($f . '_qty'), QtyMix::sum($rows, $f . '_mix', $f . '_qty'))); }
            foreach (['net', 'returns_amount', 'net_value'] as $f) { $samples[] = $money($sum($f)); }
        };
        // REPORT-NETWORK-GAPS-1: CATEGORIES' GRAND TOTAL was the one total left out, and on a busy
        // day it is wider than any single category — Ret 0 and Net 133,480 printed as "0133,480".
        foreach (['categories', 'items', 'categoryItems', 'deals'] as $key) { $sampleTotal($r[$key] ?? null); }

        // The money-only sections (ORDER TYPES, WAITERS) print in the same three columns.
        $sampleOrders = function ($rows) use (&$samples, $money) {
            $rows = collect($rows ?? []);
            foreach (['grand_total', 'returns_amount', 'net_sales'] as $f) {
                foreach ($rows as $row) { $samples[] = $money($row[$f] ?? 0); }
                $samples[] = $money($rows->sum($f));
            }
        };
        $sampleOrders($r['orderTypes'] ?? null);
        $sampleOrders($r['waiters'] ?? null);

        // BY ORDER TYPE: each type's categories and items, their totals, and its waiters.
        foreach (['categories', 'items'] as $key) {
            foreach (($r['combos'][$key] ?? []) as $rows) {
                foreach ($rows as $row) { $collect($row); }
                $sampleTotal($rows);
            }
        }
        foreach (($r['combos']['waiters'] ?? []) as $rows) { $sampleOrders($rows); }

        $c  = min(ThermalLayout::figureWidth($samples), (int) floor(($cols - 4) / 3));
        $lw = $cols - 3 * $c;
        [$indentItem, $indentChild] = ThermalLayout::indents($lw);

        $three = fn (string $label, string $a, string $b, string $d) =>
            ThermalLayout::figureRow($label, [$a, $b, $d], $lw, $c) . "\n";
        $head3 = fn () => $three('', 'Sold', 'Ret', 'Net') . $rule . "\n";

        // THERMAL-ITEM-LAYOUT-1 indents. Parent sits at the margin, a child steps in, an item steps
        // in further. How far is not a matter of taste — it is whatever the label column can still
        // afford once the three figure columns are paid for, which on 58mm is less than on 80mm.
        $indentI = str_repeat(' ', $indentItem);
        $indentC = str_repeat(' ', $indentChild);
        $indent2 = $indentC;   // the flat ITEMS list has no hierarchy, so it uses the child step

        /** The Qty and Amt lines of one entry, at a given indent. */
        $figures = fn (string $ind, $sQ, $rQ, $nQ, $sV, $rV, $nV) =>
            $three($ind . 'Qty', $qty($sQ), $qty($rQ), $qty($nQ))
            . collect(['Sold' => $sQ, 'Ret' => $rQ, 'Net' => $nQ])
                ->filter(fn ($v) => is_array($v) && QtyMix::isMixed($v['mix']))
                ->map(fn ($v, $w) => $this->wrap($ind . '  ' . $w . ' ' . QtyMix::words($v['mix'], $num), $cols, "\n" . $ind . '    ') . "\n")->implode('')
            . $three($ind . 'Amt', $money($sV), $money($rV), $money($nV));

        // A highlighted line: bold AND double-height (2x tall, width left at 1x so the
        // 42-column alignment still holds). Self-contained — it turns both off again
        // before the line ends, so the next line prints at the normal size.
        $big = fn (string $s) => $this->sizeCommand(1, 2) . self::BOLD_ON . $s . self::BOLD_OFF . self::SIZE_NORMAL;
        // A centred section header, printed big so the eye finds it.
        $header = fn (string $title) => $rule . "\n" . $big($this->center($title, $cols)) . "\n";

        // The name a reader scans for prints big; the Qty/Amt detail stays compact.
        // $underline draws ESC - under the NAME itself, so the line is exactly as wide as the name.
        // The indent stays outside it: a line that starts in the margin looks like a mistake.
        $entry = fn ($name, $sQ, $rQ, $nQ, $sV, $rV, $nV, $indent = '', $bigName = false, $underline = false) =>
            $indent
            . ($underline ? self::UNDERLINE_ON : '')
            . ($bigName ? $big(strtoupper((string) $name)) : strtoupper((string) $name))
            . ($underline ? self::UNDERLINE_OFF : '') . "\n"
            . $three($indent . 'Qty', $qty($sQ), $qty($rQ), $qty($nQ))
            . $three($indent . 'Amt', $money($sV), $money($rV), $money($nV));
        $orderRow = fn ($name, $orders, $billed, $ret, $net, $bigName = false) =>
            ($bigName ? $big(strtoupper((string) $name)) : strtoupper((string) $name)) . "\n"
            . $three((int) $orders . ' ord', $money($billed), $money($ret), $money($net));
        // A block's TOTAL: big name, and the Sold/Ret/Net figures kept bold beneath it.
        $bigTotal = fn ($sQ, $rQ, $nQ, $sV, $rV, $nV) => $big('TOTAL') . "\n"
            . self::BOLD_ON . $three('Qty', $qty($sQ), $qty($rQ), $qty($nQ))
            . $three('Amt', $money($sV), $money($rV), $money($nV)) . self::BOLD_OFF;

        // REPORT-NETWORK-BRIDGE-1: the lines under a section's total that reach NET SALES, as the
        // browser print has them. Only when the caller sent the bridge figures — without them there
        // is nothing true to print.
        $bridgeLines = function (float $lineNet, bool $excludesDeals = false) use ($r, $money, $cols, $big): string {
            if (! is_array($r['bridge'] ?? null)) {
                return '';
            }
            $out = '';
            foreach (SalesBridge::lines($r['bridge'], $lineNet, $excludesDeals) as $line) {
                $text = $this->columns($line['label'], $money($line['amount']), $cols);
                $out .= ($line['total'] ? $big($text) : $text) . "\n";
            }

            return $out;
        };

        $out = $this->center(strtoupper((string) ($r['meta']['business_name'] ?? 'SALES REPORT')), $cols) . "\n";
        $out .= $this->center('Sales Report (' . ($r['meta']['label'] ?? 'Standard') . ')', $cols) . "\n";
        $out .= $this->center(($r['meta']['date_from'] ?? '') . ' - ' . ($r['meta']['date_to'] ?? ''), $cols) . "\n";
        $out .= $this->center('Generated ' . ($r['meta']['generated'] ?? ''), $cols) . "\n";

        // OVERALL + CASH FROM SALES + PAYMENTS.
        if ($has('overview') && ! empty($r['overview'])) {
            $ov = $r['overview'];
            $out .= $header('OVERALL') . $rule . "\n";
            $out .= $this->columns('Orders', (string) ($ov['orders'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Sold Qty', QtyMix::label((float) ($ov['sold_qty'] ?? 0), $ov['sold_mix'] ?? null, $num), $cols) . "\n";
            $out .= $this->columns('Returned Qty', QtyMix::label((float) ($ov['returned_qty'] ?? 0), $ov['returned_mix'] ?? null, $num), $cols) . "\n";
            $out .= $big($this->columns('Net Qty', QtyMix::label((float) ($ov['net_qty'] ?? 0), $ov['net_mix'] ?? null, $num), $cols)) . "\n";
            $out .= $this->columns('Items Sold', $money($ov['gross_sales'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Less Discount', '-' . $money($ov['discount'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Plus Tax', $money($ov['tax'] ?? 0), $cols) . "\n";
            if ((float) ($ov['service_charge'] ?? 0) != 0.0) {
                $out .= $this->columns('Plus Service Charge', $money($ov['service_charge']), $cols) . "\n";
            }
            $out .= $this->columns('Plus Delivery Charge', $money($ov['delivery_charge'] ?? 0), $cols) . "\n";
            if ((float) ($ov['tips'] ?? 0) != 0.0) {
                $out .= $this->columns('Plus Tips', $money($ov['tips']), $cols) . "\n";
            }
            $out .= $big($this->columns('BILLED TO CUSTOMERS', $money($ov['grand_total'] ?? 0), $cols)) . "\n";
            $out .= $this->columns('Less Posted Returns', '-' . $money($ov['returns_amount'] ?? 0), $cols) . "\n";
            $out .= $big($this->columns('NET SALES', $money($ov['net_sales'] ?? 0), $cols)) . "\n";

            $out .= $header('CASH FROM SALES');
            $out .= $this->columns('Cash Collected', $money($ov['cash_collected'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Cash Refunds Paid', '-' . $money($ov['cash_refunds'] ?? 0), $cols) . "\n";
            $out .= $big($this->columns('NET CASH FROM SALES', $money($ov['net_cash_from_sales'] ?? 0), $cols)) . "\n";

            if (! empty($ov['payments'])) {
                $out .= $header('PAYMENTS COLLECTED');
                foreach ($ov['payments'] as $method => $amount) {
                    $out .= $this->columns(ucwords(str_replace('_', ' ', (string) $method)), $money($amount), $cols) . "\n";
                }
                $out .= $big($this->columns('TOTAL COLLECTED', $money(collect($ov['payments'])->sum()), $cols)) . "\n";
            }
        }

        // ORDER TYPES / WAITERS — order-level (money only).
        foreach ([['order_types', 'ORDER TYPES', $r['orderTypes'] ?? null], ['waiters', 'WAITERS', $r['waiters'] ?? null]] as [$key, $title, $rows]) {
            if ($has($key) && $rows !== null) {
                $out .= $header($title) . $head3();
                foreach ($rows as $row) {
                    $out .= $orderRow($row['label'], $row['orders'], $row['grand_total'], $row['returns_amount'], $row['net_sales'], true);
                }
                $t = collect($rows);
                $out .= $big('TOTAL') . "\n" . self::BOLD_ON
                    . $three((int) $t->sum('orders') . ' ord', $money($t->sum('grand_total')), $money($t->sum('returns_amount')), $money($t->sum('net_sales'))) . self::BOLD_OFF;
            }
        }

        // CATEGORIES (with children) — THERMAL-ITEM-LAYOUT-1.
        //
        // This section has never carried a single rule, and one category ran straight into the next
        // with its children set apart by ONE space. Beside the new ITEMS BY CATEGORY it read as a
        // wall. It gets the same three marks: the head over a solid rule, a child stepped in under
        // a dotted one, and the head's own figures at the FOOT of its block where a total belongs.
        if ($has('categories') && ($r['categories'] ?? null) !== null) {
            $out .= $header('CATEGORIES') . $head3();
            foreach ($r['categories'] as $root) {
                $children = collect($root['children'] ?? [])
                    ->filter(fn ($child) => ($child['id'] ?? null) !== ($root['id'] ?? null))
                    ->values();

                // A category with children opens with a rule and closes with a TOTAL; one without
                // is a single fact — its name and its figures — and two rules around two lines of
                // it is a fence built round a pebble.
                $out .= "\n" . $big(ThermalLayout::fit(mb_strtoupper((string) $root['name']), $cols)) . "\n"
                    . ($children->isNotEmpty() ? ThermalLayout::solid($cols) . "\n" : '');

                foreach ($children as $child) {
                    $out .= "\n" . $indentC . self::BOLD_ON
                        . ThermalLayout::fit((string) $child['name'], $cols - $indentChild)
                        . self::BOLD_OFF . "\n"
                        . $figures($indentC, QtyMix::tag($child['sold_qty'], $child['sold_mix'] ?? null), QtyMix::tag($child['returned_qty'], $child['returned_mix'] ?? null), QtyMix::tag($child['net_qty'], $child['net_mix'] ?? null),
                            $child['net'], $child['returns_amount'], $child['net_value'])
                        . ThermalLayout::dotted($cols, $indentChild) . "\n";
                }

                // A category with children is totalled; one without simply states its own figures.
                $out .= ($children->isNotEmpty() ? "\n" . $big('TOTAL') . "\n" : '') . self::BOLD_ON
                    . $figures('', QtyMix::tag($root['sold_qty'], $root['sold_mix'] ?? null), QtyMix::tag($root['returned_qty'], $root['returned_mix'] ?? null), QtyMix::tag($root['net_qty'], $root['net_mix'] ?? null),
                        $root['net'], $root['returns_amount'], $root['net_value'])
                    . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n";
            }
            $cats = collect($r['categories']);
            $out .= "\n" . $big($this->center('GRAND TOTAL', $cols)) . "\n" . self::BOLD_ON
                . $figures('', QtyMix::tag($cats->sum('sold_qty'), QtyMix::sum($cats, 'sold_mix', 'sold_qty')), QtyMix::tag($cats->sum('returned_qty'), QtyMix::sum($cats, 'returned_mix', 'returned_qty')), QtyMix::tag($cats->sum('net_qty'), QtyMix::sum($cats, 'net_mix', 'net_qty')),
                    $cats->sum('net'), $cats->sum('returns_amount'), $cats->sum('net_value'))
                . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n" . $bridgeLines((float) $cats->sum('net_value'));
        }

        // ITEMS — THERMAL-ITEM-LAYOUT-1.
        //
        // A name gets its own full-width line, fitted so it can never wrap or run off the paper,
        // and its figures sit beneath it. Entries are separated by a blank line, not a rule: a rule
        // after every one of a hundred entries is a hundred lines of roll spent saying nothing, and
        // it made the section headings sink among them.
        if ($has('items') && ($r['items'] ?? null) !== null) {
            $items = collect($r['items']);
            $out .= $header('ITEMS') . $head3();
            foreach ($items as $row) {
                $name = $row->item . ($this->meaningfulVariant($row->variant ?? null, $row->item ?? null) ? ' (' . $row->variant . ')' : '');
                $out .= "\n" . $indent2 . ThermalLayout::fit($name, $cols - $indentChild) . "\n"
                    . $figures($indent2, QtyMix::tag($row->sold_qty, $row->sold_mix ?? null), QtyMix::tag($row->returned_qty, $row->returned_mix ?? null), QtyMix::tag($row->net_qty, $row->net_mix ?? null),
                        $row->net, $row->returns_amount, $row->net_value);
            }
            // REPORT-NETWORK-ITEMS-DEALS-1: the Report Center sends ITEMS with the deal lines still in
            // them (the POS Quick Report leaves them out). A total that already holds the deals must
            // not be handed "Plus Deals" again — that printed Plus Deals 119,425 and then Plus Other
            // Charges -119,425 to cancel it.
            $itemsHoldDeals = $items->contains(fn ($row) => ! empty($row->combo_id));
            $out .= "\n" . $big('TOTAL') . "\n" . self::BOLD_ON
                . $figures('', QtyMix::tag($items->sum('sold_qty'), QtyMix::sum($items, 'sold_mix', 'sold_qty')), QtyMix::tag($items->sum('returned_qty'), QtyMix::sum($items, 'returned_mix', 'returned_qty')), QtyMix::tag($items->sum('net_qty'), QtyMix::sum($items, 'net_mix', 'net_qty')),
                    $items->sum('net'), $items->sum('returns_amount'), $items->sum('net_value'))
                . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n" . $bridgeLines((float) $items->sum('net_value'), ! $itemsHoldDeals);
        }

        // ITEMS BY CATEGORY — ITEMS-BY-CATEGORY-1, laid out by THERMAL-ITEM-LAYOUT-1.
        //
        // The same rows as ITEMS above, under their category heads with a subtotal each — the shape
        // the client's old software prints. Both may be ticked at once; they are two views of one
        // set of rows, not two sets, so no money is counted twice by printing both.
        //
        // Three levels, three marks: a PARENT closes with a solid rule, a CHILD with a dotted one,
        // and an item carries neither — only an indent. A total belongs AFTER the things it totals,
        // at the indent of whatever it is totalling, which is where a reader's eye looks for it.
        if ($has('category_items') && ($r['categoryItems'] ?? null) !== null) {
            $heads = collect($r['categoryItems']);
            $out .= $header('ITEMS BY CATEGORY') . $head3();

            foreach ($heads as $headRow) {
                $out .= "\n" . $big(ThermalLayout::fit(mb_strtoupper((string) $headRow['head']), $cols)) . "\n"
                    . ThermalLayout::solid($cols) . "\n";

                foreach ($headRow['groups'] as $group) {
                    // Only a head that really has children earns a sub-head; on 42 columns a line
                    // repeating the heading above it is paper spent saying nothing.
                    if ($headRow['nested']) {
                        $out .= "\n" . $indentC . self::BOLD_ON
                            . ThermalLayout::fit((string) $group['name'], $cols - $indentChild)
                            . self::BOLD_OFF . "\n" . ThermalLayout::dotted($cols, $indentChild) . "\n";
                    }

                    // An item steps in from whatever is directly above it: a sub-head where the
                    // parent has children, otherwise the parent itself. A flat category was
                    // spending four characters of name on a step away from nothing.
                    $itemInd = $headRow['nested'] ? $indentItem : $indentChild;
                    $itemPad = str_repeat(' ', $itemInd);

                    foreach ($group['items'] as $item) {
                        $name = $item['item'] . ($this->meaningfulVariant($item['variant'] ?? null, $item['item'] ?? null) ? ' (' . $item['variant'] . ')' : '');
                        $out .= "\n" . $itemPad . ThermalLayout::fit($name, $cols - $itemInd) . "\n"
                            . $figures($itemPad, QtyMix::tag($item['sold_qty'], $item['sold_mix'] ?? null), QtyMix::tag($item['returned_qty'], $item['returned_mix'] ?? null), QtyMix::tag($item['net_qty'], $item['net_mix'] ?? null),
                                $item['net'], $item['returns_amount'], $item['net_value']);
                    }

                    if ($headRow['nested']) {
                        $out .= "\n" . $indentC . self::BOLD_ON . 'TOTAL' . self::BOLD_OFF . "\n"
                            . $figures($indentC, QtyMix::tag($group['sold_qty'], $group['sold_mix'] ?? null), QtyMix::tag($group['returned_qty'], $group['returned_mix'] ?? null), QtyMix::tag($group['net_qty'], $group['net_mix'] ?? null),
                                $group['net'], $group['returns_amount'], $group['net_value'])
                            . ThermalLayout::dotted($cols, $indentChild) . "\n";
                    }
                }

                $out .= "\n" . $big('TOTAL') . "\n" . self::BOLD_ON
                    . $figures('', QtyMix::tag($headRow['sold_qty'], $headRow['sold_mix'] ?? null), QtyMix::tag($headRow['returned_qty'], $headRow['returned_mix'] ?? null), QtyMix::tag($headRow['net_qty'], $headRow['net_mix'] ?? null),
                        $headRow['net'], $headRow['returns_amount'], $headRow['net_value'])
                    . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n";
            }

            $out .= "\n" . $big($this->center('GRAND TOTAL', $cols)) . "\n" . self::BOLD_ON
                . $figures('', QtyMix::tag($heads->sum('sold_qty'), QtyMix::sum($heads, 'sold_mix', 'sold_qty')), QtyMix::tag($heads->sum('returned_qty'), QtyMix::sum($heads, 'returned_mix', 'returned_qty')), QtyMix::tag($heads->sum('net_qty'), QtyMix::sum($heads, 'net_mix', 'net_qty')),
                    $heads->sum('net'), $heads->sum('returns_amount'), $heads->sum('net_value'))
                . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n" . $bridgeLines((float) $heads->sum('net_value'), true);
        }

        // DEALS — DEAL-CATEGORY-1.
        //
        // Printed under their own heads, the way the client's old software has always printed
        // DEALS / MIDNIGHT DEAL 1 / CLASSIC PLATTER, each with its own subtotal. ITEMS above no
        // longer carries them, so the two sections together are the whole of the trading.
        // THERMAL-ITEM-LAYOUT-1 gives it the shape ITEMS BY CATEGORY has: a head over a solid rule,
        // its deals stepped in beneath, and the head's own total at the foot of the block.
        if ($has('deals') && ($r['deals'] ?? null) !== null) {
            $deals = collect($r['deals']);
            $out .= $header('DEALS') . $head3();

            // The rows arrive already grouped by head and ordered within it; groupBy keeps that.
            foreach ($deals->groupBy(fn ($row) => $row['head'] ?? 'Uncategorised') as $headName => $rows) {
                $out .= "\n" . $big(ThermalLayout::fit(mb_strtoupper((string) $headName), $cols)) . "\n"
                    . ThermalLayout::solid($cols) . "\n";

                foreach ($rows as $row) {
                    // A deal name is the longest text on the whole slip — "EXCLUSIVE DEAL 1 - 2
                    // ZINGER + 2 SINGAPOREAN RICE + 4 DRINKS" is 59 characters on 42 of paper.
                    $out .= "\n" . $indentC . ThermalLayout::fit((string) $row['deal'], $cols - $indentChild) . "\n"
                        . $figures($indentC, QtyMix::tag($row['sold_qty'], $row['sold_mix'] ?? null), QtyMix::tag($row['returned_qty'], $row['returned_mix'] ?? null), QtyMix::tag($row['net_qty'], $row['net_mix'] ?? null),
                            $row['net'], $row['returns_amount'], $row['net_value']);
                }

                $g = collect($rows);
                $out .= "\n" . $big('TOTAL') . "\n" . self::BOLD_ON
                    . $figures('', QtyMix::tag($g->sum('sold_qty'), QtyMix::sum($g, 'sold_mix', 'sold_qty')), QtyMix::tag($g->sum('returned_qty'), QtyMix::sum($g, 'returned_mix', 'returned_qty')), QtyMix::tag($g->sum('net_qty'), QtyMix::sum($g, 'net_mix', 'net_qty')),
                        $g->sum('net'), $g->sum('returns_amount'), $g->sum('net_value'))
                    . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n";
            }

            $out .= "\n" . $big($this->center('GRAND TOTAL', $cols)) . "\n" . self::BOLD_ON
                . $figures('', QtyMix::tag($deals->sum('sold_qty'), QtyMix::sum($deals, 'sold_mix', 'sold_qty')), QtyMix::tag($deals->sum('returned_qty'), QtyMix::sum($deals, 'returned_mix', 'returned_qty')), QtyMix::tag($deals->sum('net_qty'), QtyMix::sum($deals, 'net_mix', 'net_qty')),
                    $deals->sum('net'), $deals->sum('returns_amount'), $deals->sum('net_value'))
                . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n";
        }

        // BY ORDER TYPE — REPORT-NETWORK-GAPS-1. The browser print has carried this section since
        // ORDER-TYPE-COMBOS; the slip never had it, so ticking it printed the heading and nothing.
        // Same order as the browser: every type's categories, then every type's items, then every
        // type's waiters. Under a categories or items TOTAL the type's own charges close it on its
        // NET SALES, as the browser's $otBridge does, and only when there is a charge to explain.
        if ($has('order_type_combos') && ($r['combos'] ?? null) !== null) {
            $combos = $r['combos'];
            $out .= $header('BY ORDER TYPE');
            $typeBridge = function (string $type) use ($combos, $money, $cols, $big): string {
                $t = $combos['totals'][$type] ?? null;
                if (! $t || abs((float) $t['net_charges']) <= 0.01) {
                    return '';
                }

                return $this->columns('Plus Delivery & Other Charges', $money($t['net_charges']), $cols) . "\n"
                    . $big($this->columns('= NET SALES', $money($t['net_sales']), $cols)) . "\n";
            };

            foreach (['categories' => 'CATEGORIES', 'items' => 'ITEMS'] as $key => $word) {
                foreach (($combos[$key] ?? []) as $type => $rows) {
                    $g = collect($rows);
                    $out .= "\n" . $big(ThermalLayout::fit(mb_strtoupper((string) $type) . ' - ' . $word, $cols)) . "\n" . $head3();
                    foreach ($g as $row) {
                        $out .= "\n" . $indent2 . ThermalLayout::fit((string) $row['label'], $cols - $indentChild) . "\n"
                            . $figures($indent2, QtyMix::tag($row['sold_qty'], $row['sold_mix'] ?? null), QtyMix::tag($row['returned_qty'], $row['returned_mix'] ?? null), QtyMix::tag($row['net_qty'], $row['net_mix'] ?? null),
                                $row['net'], $row['returns_amount'], $row['net_value']);
                    }
                    $out .= "\n" . $big('TOTAL') . "\n" . self::BOLD_ON
                        . $figures('', QtyMix::tag($g->sum('sold_qty'), QtyMix::sum($g, 'sold_mix', 'sold_qty')), QtyMix::tag($g->sum('returned_qty'), QtyMix::sum($g, 'returned_mix', 'returned_qty')), QtyMix::tag($g->sum('net_qty'), QtyMix::sum($g, 'net_mix', 'net_qty')),
                            $g->sum('net'), $g->sum('returns_amount'), $g->sum('net_value'))
                        . self::BOLD_OFF . ThermalLayout::solid($cols) . "\n" . $typeBridge((string) $type);
                }
            }

            foreach (($combos['waiters'] ?? []) as $type => $rows) {
                $g = collect($rows);
                $out .= "\n" . $big(ThermalLayout::fit(mb_strtoupper((string) $type) . ' - WAITERS', $cols)) . "\n" . $head3();
                foreach ($g as $row) {
                    $out .= $orderRow($row['label'], $row['orders'], $row['grand_total'], $row['returns_amount'], $row['net_sales'], true);
                }
                $out .= $big('TOTAL') . "\n" . self::BOLD_ON
                    . $three((int) $g->sum('orders') . ' ord', $money($g->sum('grand_total')), $money($g->sum('returns_amount')), $money($g->sum('net_sales'))) . self::BOLD_OFF;
            }
        }

        // CANCELLATIONS.
        if ($has('cancellations') && ($r['cancellations'] ?? null) !== null) {
            $out .= $header('CANCELLATIONS');
            $rows = $r['cancellations']['rows'] ?? [];
            if (empty($rows)) {
                $out .= 'No cancellations in this period.' . "\n";
            }
            foreach ($rows as $row) {
                $out .= ThermalLayout::fit(strtoupper((string) $row['item']), $cols) . "\n";
                // The reason line carries an order type AND a reason, so it is the other place a
                // long string used to walk off the roll: "Dine In / Order cancelled by customer"
                // plus its count came to 47 characters on 42 of paper.
                $right = $row['events'] . ' x  -' . $qty($row['qty']);
                $left  = ThermalLayout::fit('  ' . $row['order_type'] . ' / ' . $row['reason'],
                    max(4, $cols - mb_strlen($right) - 1));
                $out .= $this->columns($left, $right, $cols) . "\n";
            }
            $out .= $big($this->columns('TOTAL', ($r['cancellations']['total_events'] ?? 0) . ' x  -' . $qty($r['cancellations']['total_qty'] ?? 0), $cols)) . "\n";
        }

        // CASH & BANK.
        if ($has('cash_bank') && ($r['cashBank'] ?? null) !== null) {
            $cb = $r['cashBank'];
            $out .= $header('CASH & BANK');
            $out .= $this->columns('Opening Cash (float)', $money($cb['shifts']['opening_cash'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Expected Cash', $money($cb['expected_cash_formula'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Counted Cash', $money($cb['shifts']['counted_cash'] ?? 0), $cols) . "\n";
            $out .= $this->columns('Variance', $money($cb['shifts']['cash_variance'] ?? 0), $cols) . "\n";
            foreach (($cb['movements'] ?? []) as $m) {
                $out .= $this->columns($m['label'] . ' (' . $m['direction'] . ')', $money($m['amount']), $cols) . "\n";
            }
            $out .= self::BOLD_ON . $this->columns('Net Cash Movement', $money($cb['net_cash_movement'] ?? 0), $cols) . self::BOLD_OFF . "\n";
        }

        // PARTNER SHARE — PARTNER-SHARE-1. Per partner: what each side owes, then the net.
        if ($has('partner_share') && ($r['partnerShare'] ?? null) !== null) {
            $out .= $header('PARTNER SHARE');
            foreach ($r['partnerShare'] as $p) {
                $out .= $big(strtoupper((string) $p['partner'])) . "\n";
                foreach (['partner_pays' => $p['partner'] . ' pays us', 'we_pay' => 'We pay ' . $p['partner']] as $side => $label) {
                    $out .= self::BOLD_ON . strtoupper($label) . self::BOLD_OFF . "\n";
                    foreach ($p[$side] as $row) {
                        $out .= strtoupper((string) $row['item']) . "\n";
                        $out .= $this->columns('  ' . $qty($row['net_qty']) . ' x ' . $money($row['rate']), $money($row['amount']), $cols) . "\n";
                    }
                    $out .= self::BOLD_ON . $this->columns('Total', $money($p[$side . '_total']), $cols) . self::BOLD_OFF . "\n";
                }
                $netLabel = $p['net'] >= 0 ? 'NET: WE PAY' : 'NET: THEY PAY';
                $out .= $big($this->columns($netLabel, $money(abs($p['net'])), $cols)) . "\n" . $rule . "\n";
            }
        }

        // SLIP-END-LINES-1: last rule, then the cut. No blank lines; the cut feeds to the cutter itself.
        return $out . $rule . "\n" . self::CUT;
    }

    private function receipt(SalesOrder $sale): string
    {
        // PRINT-FORMAT-PARITY-1: the physical slip honours the SAME saved layout as the
        // browser preview (missing row keeps every toggle's documented default), the order
        // type leads the ticket, and items are single-line with a qty prefix.
        $layout = $this->layoutFor($sale->branch_id, 'receipt');
        $show = fn (string $field, bool $default = true) => $layout === null ? $default : (bool) $layout->{$field};
        $out = '';

        // A RECEIPT SCALES IN HEIGHT ONLY.
        //
        // Every money row here is a 42-column two-column layout — label left, amount right. Double
        // WIDTH halves that to 21 and the amounts would no longer line up under one another, which
        // on a customer's bill is worse than small text. Taller characters cost nothing: the line
        // still holds 42 characters, so Subtotal / Discount / Total stay in their column.
        $tall = ['w' => 1, 'h' => $this->scaleFor($layout?->font_size)['h']];
        // The item rows carry their OWN size: item_font_size when set, otherwise the receipt font —
        // so the client can shrink long-name rows without touching the totals block. Height-only,
        // like the receipt, so the money columns keep their width.
        $rowTall  = ['w' => 1, 'h' => $this->scaleFor($layout?->item_font_size ?? $layout?->font_size)['h']];
        $dividers = $show('show_column_dividers', false);

        if ($show('show_branch_name')) {
            $out .= $this->center($sale->branch?->name ?? 'Receipt') . "\n";
        }
        if ($show('show_branch_address') && $sale->branch?->address) {
            $out .= $this->center($sale->branch->address) . "\n";
        }
        if ($show('show_branch_phone') && $sale->branch?->phone) {
            $out .= $this->center('Tel: ' . $sale->branch->phone) . "\n";
        }
        if ($show('show_tax_number') && $sale->branch?->tax_number) {
            $out .= $this->center('Tax No: ' . $sale->branch->tax_number) . "\n";
        }
        $headerText = trim((string) ($layout?->header_text ?? ''));
        if ($headerText !== '') {
            $out .= $this->center($headerText) . "\n";
        }
        $out .= str_repeat('-', 42) . "\n";
        if ($show('show_order_type')) {
            $out .= $this->center('** ' . strtoupper(str_replace('_', ' ', $sale->order_type ?? 'SALE')) . ' **') . "\n";
            $out .= str_repeat('-', 42) . "\n";
        }
        // ORDER-DAY-NO-1: the number the counter calls out, big, above the long receipt number.
        if (($dayNo = $this->dayNo($sale, $layout)) !== null) {
            $out .= $this->scaled('Order No: ' . $dayNo, ['w' => 2, 'h' => 2], true, true);
        }
        if ($show('show_order_no')) {
            $out .= "Receipt: {$sale->sale_no}\n";
        }
        $out .= $this->billBarcode($sale, $layout);
        $tz = $this->printTz($sale);
        $out .= 'Date: ' . ($sale->sale_date ? $sale->sale_date->copy()->timezone($tz)->format('d/m/Y h:i A') : '') . "\n";
        if ($show('show_cashier_name')) {
            $out .= 'Cashier: ' . ($sale->createdBy?->name ?? '-') . "\n";
        }
        // Customer name AND contact number on the bill (default ON for receipts) — the delivery
        // rider and the counter both need the number; typed walk-in details count too.
        // BOLD: everything the delivery rider reads off the bill at the door — who, which number,
        // which address. The cashier's and system's own reference lines stay normal weight.
        //
        // RECEIPT-CUSTOMER-SIZE-1 — and those three lines can be BIGGER. The client asked for the
        // phone and address to be larger on the delivery bill; they were fixed at normal size while
        // only the items and totals followed the layout. `customer_font_size` uses the same bands as
        // every other size box (15–17 tall, 18–20 tall + wide, wrapped to 21). NULL keeps the exact
        // bytes this bill printed before, so no tenant's paper changes until someone sets it.
        $customerSize = $layout?->customer_font_size ?? null;
        $customerLine = fn (string $text): string => $customerSize === null
            ? self::BOLD_ON . $text . self::BOLD_OFF . "\n"
            : $this->scaled($text, $this->scaleFor((int) $customerSize), true);
        if ($show('show_customer_name')) {
            $customerName = $sale->customer_name ?: $sale->customer?->name;
            $customerPhone = $sale->customer_phone ?: $sale->customer?->phone;
            if ($customerName) {
                $out .= $customerLine('Customer: ' . $customerName);
            }
            if ($customerPhone) {
                $out .= $customerLine('Phone: ' . $customerPhone);
            }
        }

        if ($show('show_table_info')) {
            if ($sale->restaurantTable) {
                $out .= 'Table: ' . $sale->restaurantTable->table_no . "\n";
            }
            if ($sale->restaurantWaiter) {
                $out .= 'Waiter: ' . $sale->restaurantWaiter->name . "\n";
            }
        }
        if ($show('show_delivery_details')) {
            if ($sale->deliveryChannel) {
                $out .= 'Channel: ' . $sale->deliveryChannel->name . "\n";
            }
            if ($sale->deliveryRider) {
                $out .= self::BOLD_ON . 'Rider: ' . $sale->deliveryRider->name . self::BOLD_OFF . "\n";
            }
            if ($sale->delivery_address) {
                $out .= $customerLine('Deliver to: ' . $sale->delivery_address);
            }
        }
        if ($show('show_vehicle_number') && $sale->vehicle_number) {
            $out .= self::BOLD_ON . 'Vehicle: ' . $sale->vehicle_number . self::BOLD_OFF . "\n";
        }

        $w = $this->scaledWidth($tall);   // 42 (receipts scale height-only)

        // Measure the numeric columns against the WHOLE table first (short money — no forced .00),
        // so whole-rupee prices shrink the numbers and hand the freed width to the item name.
        $printable = $sale->lines->filter(fn ($l) => ($l->line_kind ?? 'standard') !== 'component');
        // WEBSITE-ADDON-OWN-LINE-1: a paid add-on is its own row (qty · rate · amount); the item row keeps its own price.
        // Keyed by the line OBJECT, not its id — a preview builds lines in memory that have no id yet.
        $split = [];
        foreach ($printable as $l) {
            $split[spl_object_id($l)] = \App\Support\ReceiptAddonRows::forLine($l);
        }
        $measure = [];
        foreach ($printable as $l) {
            $parts = $split[spl_object_id($l)];
            $measure[] = [$this->quantity((float) $l->quantity), $this->money($parts['rate']), $this->money($parts['amount'])];
            foreach ($parts['rows'] as $row) {
                $measure[] = [$this->quantity($row['qty']), $this->money($row['rate']), $this->money($row['amount'])];
            }
        }
        [$nameW, $qtyW, $rateW, $amountW] = $this->receiptColumnWidths($measure, $w, $dividers);

        $out .= str_repeat('-', 42) . "\n";
        // COLUMN HEADER — Item | Qty | Rate | Amount, the layout the client's bill reads by.
        $out .= $this->sized($this->itemColumns('Item', 'Qty', 'Rate', 'Amount', $nameW, $qtyW, $rateW, $amountW, $dividers), $rowTall, true);
        $out .= str_repeat('-', 42) . "\n";

        foreach ($sale->lines as $line) {
            if (($line->line_kind ?? 'standard') === 'component') {
                continue;
            }

            // Item row in columns: description (wraps) | qty | unit rate | line amount. The numbers
            // keep their own columns, so a long name never collides with them.
            $parts = $split[spl_object_id($line)];
            $out .= $this->sized($this->itemColumns(
                (string) ($line->product_name ?? ''),
                $this->quantity((float) $line->quantity),
                $this->money($parts['rate']),
                $this->money($parts['amount']),
                $nameW, $qtyW, $rateW, $amountW, $dividers
            ), $rowTall);

            // DEAL-BILL-NO-VARIANT-1: a deal's line names the deal and nothing else. The POS hands the
            // deal line its FIRST item's product (the rice), and the server stores that product's
            // default variant on it — so the bill printed "(Changezi Pulao Rice)" under every
            // Changezi platter as if it were the only thing inside. Never a variant under a deal.
            if (($line->line_kind ?? 'standard') !== 'combo_header'
                && $this->meaningfulVariant($line->variant_name, $line->product_name)) {
                $out .= $this->sized('  (' . $line->variant_name . ')' . "\n", $rowTall);
            }
            // MEDICAL-COUNTER-1: "2 Strip = 20 Tablet · B:PN2410-07 EXP:09/28" under a medicine sold in a pack.
            if ($packLine = \App\Support\CounterPacks::receiptLine($line)) {
                $out .= $this->sized('  ' . $packLine . "\n", $rowTall);
            }

            // Free choices (and price cuts) sit UNDER the item as name-only sub-rows; a component has no price.
            foreach ($parts['labels'] as $modifier) {
                $label = '  + ' . $modifier['name'];
                $delta = (float) ($modifier['price_delta'] ?? 0);
                if ($delta !== 0.0) {
                    $label .= ' (' . ($delta > 0 ? '+' : '') . number_format($delta, 2) . ')';
                }
                $out .= $this->sized($label . "\n", $rowTall);
            }
            // ITEM-NOTE-1: the typed instruction, only where the bill layout switch is on (OFF / no row = none). Under the
            // item's free choices and above a paid add-on row, where the browser bill (receipt.blade.php) puts it; wrapped to
            // the bill width with its indent, so a long one never runs off the paper.
            if ($line->kitchen_note && $this->itemNoteOn($layout)) {
                $out .= $this->subRow('  * ' . $line->kitchen_note, $rowTall);
            }
            // WEBSITE-ADDON-OWN-LINE-1: a PAID add-on is its own row — how many, at what, for how much — so the
            // packer reads "2 sauces", not a "+100" folded into the rice's rate.
            foreach ($parts['rows'] as $row) {
                // Indented two spaces like the free-choice labels above, so the row reads as part of its item.
                $out .= $this->sized($this->itemColumns(
                    '+ ' . $row['name'],
                    $this->quantity($row['qty']),
                    $this->money($row['rate']),
                    $this->money($row['amount']),
                    $nameW, $qtyW, $rateW, $amountW, $dividers, '  '
                ), $rowTall);
            }

            // COMBO-RECEIPT-NAME-ONLY: a deal prints its NAME + price only — its component breakdown
            // is NOT listed on the customer receipt/bill (the KOT still carries every component).
            if (($line->line_kind ?? 'standard') !== 'combo_header') {
                foreach ($sale->lines->where('parent_sales_order_line_id', $line->id) as $component) {
                    $componentQty = $this->quantity((float) $component->quantity) . $this->unitSuffix($component->unit_code);
                    $out .= $this->sized('  - ' . $componentQty . ' x ' . ($component->product_name ?? '') . "\n", $rowTall);
                }
            }

            // A separator after each item (with its modifiers/components) so rows read as boxes.
            $out .= str_repeat('-', 42) . "\n";
        }

        $out .= $this->scaled($this->columns('Subtotal', $this->money((float) $sale->subtotal), 42), $tall);

        if ((float) $sale->discount_amount > 0) {
            $out .= $this->scaled($this->columns('Discount', '-' . $this->money((float) $sale->discount_amount), 42), $tall);
        }
        if ((float) $sale->tax_amount > 0) {
            $out .= $this->scaled($this->columns('Tax', $this->money((float) $sale->tax_amount), 42), $tall);
        }
        if ((float) ($sale->service_charge_amount ?? 0) > 0) {
            $out .= $this->scaled($this->columns('Service Charge', $this->money((float) $sale->service_charge_amount), 42), $tall);
        }
        if ((float) ($sale->delivery_charge_amount ?? 0) > 0) {
            $out .= $this->scaled($this->columns('Delivery Charge', $this->money((float) $sale->delivery_charge_amount), 42), $tall);
        }
        if ((float) ($sale->tip_amount ?? 0) > 0) {
            $out .= $this->scaled($this->columns('Tip', $this->money((float) $sale->tip_amount), 42), $tall);
        }

        // The amount the customer actually owes is the one line they look for — always bold.
        $out .= $this->scaled($this->columns('TOTAL', $this->money((float) $sale->grand_total), 42), $tall, true);
        $out .= $this->scaled($this->columns('Paid', $this->money((float) $sale->paid_amount), 42), $tall);
        $out .= $this->scaled($this->columns('Change', $this->money((float) $sale->change_amount), 42), $tall);

        $out .= str_repeat('-', 42) . "\n";

        if ($show('show_payment_breakdown')) {
            foreach ($sale->payments as $payment) {
                $methodName = $payment->method?->name ?? ucfirst($payment->payment_method ?? 'Payment');
                // Show the physical cash handed over (tendered) when captured — "Cash 5,000.00 /
                // Change 1,400.00" tells the drawer story; applied-only amounts hide the change.
                $out .= $this->columns($methodName, $this->money((float) ($payment->tendered_amount ?? $payment->amount)), 42) . "\n";
            }
            $out .= str_repeat('-', 42) . "\n";
        }

        $footerText = trim((string) ($layout?->footer_text ?? ''));
        $out .= $this->center($footerText !== '' ? $footerText : 'Thank you for your visit!') . "\n";
        // Branding default: ON for receipts unless the branch layout explicitly turns it off.
        if ($show('show_bingoo_branding')) {
            $out .= $this->brandingFooter();
        }

        // SLIP-END-LINES-1 (17 Nov): no blank lines before the cut. The cut (GS V 66 0) feeds the last line
        // to the cutter by itself, as the KOT has always done. The 2 lines here were ~0.8 cm of empty paper
        // under every bill and bill preview (owner: "KOT, reminder, preview sub pe fix karo").
        return $out . self::CUT;
    }

    /**
     * A variant is worth printing only when it ADDS information — i.e. it differs from the product
     * name. Many products carry a variant named exactly like the product (e.g. ALU-EXTRA-PIECE), and
     * printing "(ALU-EXTRA-PIECE)" under "ALU-EXTRA-PIECE" is pure noise on a ticket.
     */
    private function meaningfulVariant(?string $variant, ?string $productName): bool
    {
        $variant = trim((string) $variant);

        return $variant !== '' && strcasecmp($variant, trim((string) $productName)) !== 0;
    }

    private function kot(SalesOrder $sale, PrintJob $job): string
    {
        $payload        = $job->payload ?? [];
        $isReprint      = !empty($payload['is_reprint']);
        $eventType      = $payload['kot_event_type'] ?? ($isReprint ? 'duplicate' : 'normal');
        $sequenceNo     = (int) ($payload['kot_sequence_no'] ?? 0);
        $copyNo         = (int) ($payload['copy_no'] ?? 1);
        $lineQuantities = collect($payload['line_quantities'] ?? []);

        $lineIds = collect($payload['line_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter()
            ->values();

        $lines = $lineIds->isNotEmpty()
            ? $sale->lines->whereIn('id', $lineIds)->values()
            : $sale->lines;

        if ($eventType === 'cancel' && !empty($payload['line_snapshots'])) {
            $lines = collect($payload['line_snapshots'])->map(fn ($line) => (object) $line);
        }

        // KOT-REPRINT-BLANK-1 — a reprint must never hand the kitchen an empty ticket.
        //
        // The ids above are frozen into the job, but the LINES are read live, and saving a held bill
        // deletes and recreates every line with a new id. After that the whereIn matches nothing and
        // the ticket printed its heading over an empty list — no items, no error, and not even the
        // station name, which is built from the items. On 31 Aug six of order 465's tickets were in
        // that state, and 45 of Kashif Food's 81 tickets that day, though none had actually been
        // reprinted.
        //
        // The job already carries a complete snapshot of what it sent — the cancellation path prints
        // from exactly this. So when the live lines are gone, fall back to it: a reprint is a copy of
        // what WAS sent, and the snapshot is that record. Only when nothing resolves, so a normal
        // reprint keeps reading live and stays identical to today.
        if ($lines->isEmpty() && ! empty($payload['line_snapshots'])) {
            $lines = collect($payload['line_snapshots'])->map(fn ($line) => (object) $line);
        }

        // PRINT-FORMAT-PARITY-1: honour the saved KOT layout like the browser preview does,
        // lead with the ORDER TYPE (kitchen reads it first), single-line item + qty column.
        $layout = $this->layoutFor($sale->branch_id, 'kot');
        $show = fn (string $field, bool $default = true) => $layout === null ? $default : (bool) $layout->{$field};
        $out = '';

        // What the kitchen READS gets the configured scale; order numbers and the printed-at
        // stamp stay small, because they are reference data nobody cooks from.
        $big = $this->scaleFor($layout?->kot_font_size);
        // Item rows and the TIME line each carry their OWN size when set, so the kitchen can shrink
        // the rows and drop the clock a band smaller than the food lines without shrinking the big
        // heading. NULL falls back to the KOT font, so nothing changes until a value is set.
        $rowBig   = $this->scaleFor($layout?->item_font_size ?? $layout?->kot_font_size);
        $timeBig  = $this->scaleFor($layout?->time_font_size ?? $layout?->kot_font_size);
        // KOT-CANCEL-CROSS-1: the order type line and the TABLE line carry their own size too (Khatri's owner,
        // 28 Nov: "order type thora bara, table bhi"). NULL = the KOT font, so no ticket changes until set.
        $typeBig  = $this->scaleFor($layout?->order_type_font_size ?? $layout?->kot_font_size);
        $tableBig = $this->scaleFor($layout?->table_font_size ?? $layout?->kot_font_size);
        $dividers = $show('show_column_dividers', false);
        // Divider prints at NORMAL width (scaled() resets size), so it must span the FULL paper — 42
        // dashes on 80mm. Dividing by the KOT font width made it only ~21 at a big font, ending the
        // line halfway across the ticket. (The receipt already uses the full 42.)
        $rule = str_repeat('-', self::COLS_80MM);

        $headerText = trim((string) ($layout?->header_text ?? ''));
        if ($headerText !== '') {
            $out .= $this->center($headerText) . "\n";
        }

        // KOT-HEADING-STARS-1 — Khatri ke client ne parchi par likha tha "star remove". Magar ye
        // code chaaron chalti hui businesses ki parchi chhapta hai aur maang sirf ek ki hai, is
        // liye sitare hataye NAHI — switch ke peeche rakhe. Default `true` = aaj wali soorat, to
        // deploy ke din kisi ki parchi nahi badalti; sirf jab operator Edit Layout me band kare.
        //
        // ⚠️ `$show()` JAAN-BOOJH KAR istemal NAHI kiya. Us ka default SIRF us soorat me chalta
        // hai jab POORA `$layout` null ho:
        //
        //     $show = fn ($f, $default = true) => $layout === null ? $default : (bool) $layout->{$f};
        //
        // Yani row maujood ho magar column na ho — us tenant par jahan migration abhi chali hi
        // nahi — to `(bool) null` yani FALSE milta aur sitare CHUP-CHAAP gayab ho jate. Theek
        // wohi cheez jis se bachne ke liye ye switch banaya gaya tha. (Ye farq sabotage ne pakra:
        // pehli koshish me `$show()` istemal hua tha aur poora suite hara reh gaya tha, kyunki
        // test ki row me column ka DB default pehle se baitha tha.)
        //
        // Is liye yahan khud null-safe parha ja raha hai. `$show` ko badalna ghalat hota: wo har
        // doosre toggle par asar dalta, aur un me se kai ka durust default FALSE hai.
        $stars = $layout === null ? true : (bool) ($layout->show_heading_stars ?? true);
        $kotLabel = match ($eventType) {
            'cancel' => 'CANCEL KOT #' . $sequenceNo,
            'addition' => 'ADDITION KOT #' . $sequenceNo,
            'duplicate' => 'DUPLICATE KOT #' . $sequenceNo,
            default => 'KOT #' . ($sequenceNo ?: 1),
        };
        $heading = $stars ? '*** ' . $kotLabel . ' ***' : $kotLabel;
        $headingScale = $big;
        // KOT-CANCEL-CROSS-1 — a cancel ticket used to differ from the order's own ticket by the one word
        // CANCEL, at the same size as every other big line, and its item rows are identical. In a rush the
        // kitchen cooks it again. With the KOT layout switch on, the cancel heading is crossed on both
        // sides and at least double size (21 characters a line: "XX CANCEL KOT #99 XX" is 20). The crosses
        // replace the stars on a cancel ticket. Read null-safe for the same reason as the stars above: a
        // row from before the migration has no such attribute and must print today's ticket.
        if ($eventType === 'cancel' && $layout !== null && (bool) ($layout->show_cancel_cross ?? false)) {
            $heading = 'XX ' . $kotLabel . ' XX';
            $headingScale = ['w' => max($big['w'], 2), 'h' => max($big['h'], 2)];
        }
        // The heading (KOT / CANCEL KOT / ADDITION KOT) reads at the same big scale as the order
        // type and category below it — a cancel ticket the kitchen can read across the pass.
        $out .= $this->scaled($heading, $headingScale, true, true);
        if ($eventType === 'duplicate') {
            $out .= $this->center('DUPLICATE ' . max($copyNo, 1)) . "\n";
        }
        $orderTypeLabel = strtoupper(str_replace('_', ' ', $sale->order_type ?? 'SALE'));
        $out .= $this->scaled($stars ? '** ' . $orderTypeLabel . ' **' : $orderTypeLabel, $typeBig, true, true);
        // ORDER-DAY-NO-1: the order's number of the day (DI-129) right under its type, at least double size —
        // the same number on the first KOT, every addition KOT and the bill.
        if (($dayNo = $this->dayNo($sale, $layout)) !== null) {
            $out .= $this->scaled($dayNo, ['w' => max($tableBig['w'], 2), 'h' => max($tableBig['h'], 2)], true, true);
        }
        // One ticket per category — name the category so the station knows the slip is theirs.
        // The show_category_header toggle (default ON) lets a single-station kitchen drop this line.
        if ($show('show_category_header', true) && ! empty($payload['kot_category'])) {
            // The [ ] decoration costs four characters. At double width that is a fifth of the
            // line, and a category that nearly fits wraps its closing bracket onto a line of its
            // own. Keep the brackets only while they earn their space.
            $category = strtoupper((string) $payload['kot_category']);
            $bracketed = '[ ' . $category . ' ]';
            $catWidth = (int) floor(self::COLS_80MM / max(1, $big['w']));
            $out .= $this->scaled(mb_strlen($bracketed) <= $catWidth ? $bracketed : $category, $big, true, true);
        }
        // The browser KOT always honoured show_branch_name; the paper never printed it at all, so
        // the toggle changed the preview and not the ticket. Same gate on both now.
        if ($show('show_branch_name') && $sale->branch?->name) {
            $out .= $this->center($sale->branch->name) . "\n";
        }
        if ($show('show_order_no')) {
            $out .= $this->center($sale->sale_no ?? '') . "\n";
        }
        $out .= $this->billBarcode($sale, $layout);
        $out .= $rule . "\n";

        if ($show('show_table_info')) {
            if ($sale->restaurantTable) {
                $out .= $this->scaled('TABLE: ' . $sale->restaurantTable->table_no, $tableBig, true);
            }
            if ($sale->restaurantWaiter) {
                $out .= $this->scaled('WAITER: ' . strtoupper($sale->restaurantWaiter->name), $big, true);
            }
        }
        if ($show('show_cashier_name') && $sale->createdBy) {
            $out .= 'CASHIER: ' . $sale->createdBy->name . "\n";
        }
        if ($show('show_vehicle_number') && $sale->vehicle_number) {
            $out .= $this->scaled('VEHICLE: ' . $sale->vehicle_number, $big, true);
        }
        // KOT-TIME-TRUTH-1: parchi ka waqt ab ORDER ka hai, chhapne ka nahi.
        //
        // Pehle yahan seedha now() tha, is liye saat din purani KOT reprint karne par aaj ki
        // tareekh chhapti thi — kitchen ke liye ye parchi taaza dikhti thi. Ab waqt us ROUND ka
        // hai jiska ye khana hai (KotTicketTime), aur duplicate par nikalne ka waqt apni alag
        // line me — dono cheezein chahiye, ek doosre ki jagah nahi.
        //
        // The old ticket led with a big wall-clock time; the date is reference and stays small.
        // TIME honours time_font_size so the kitchen can shrink the clock below the food rows.
        $tz      = $this->printTz($sale);
        $ordered = (\App\Support\KotTicketTime::orderedAt($job, $sale) ?? now())->timezone($tz);
        $out .= $this->scaled('TIME: ' . $ordered->format('h:i A'), $timeBig, true);
        $out .= $ordered->format('D d-M-Y') . "\n";
        if ($reprintAt = \App\Support\KotTicketTime::reprintAt($job)) {
            $out .= 'REPRINT: ' . $reprintAt->timezone($tz)->format('d/m/Y h:i A') . "\n";
        }
        $out .= $rule . "\n";
        // Qty | Item column header (no price — a kitchen ticket carries none), at the row scale.
        $out .= $this->sized($this->qtyItemColumns('QTY', 'ITEM', $this->scaledWidth($rowBig), $dividers), $rowBig, true);
        $out .= $rule . "\n";

        // COMBO-KOT-DEAL-NAME-1: name the deal under each of its components.
        //
        // A KOT is split by category, and the combo HEADER line is skipped below — so the grill
        // station sees three loose kebabs with no way to know they are one platter, and plates them
        // separately. The reminder never had this problem: it nests components under the header, so
        // the deal name is already on it and is deliberately left alone.
        //
        // Read once for the whole ticket, keyed by combo id. Snapshot lines (a cancel KOT) are plain
        // stdClass and may carry no combo_id at all — hence the null-safe read.
        $comboIds = collect($lines)->map(fn ($l) => (int) ($l->combo_id ?? 0))->filter()->unique()->values();
        $comboNames = $comboIds->isEmpty()
            ? collect()
            : \Illuminate\Support\Facades\DB::connection('tenant')->table('combos')
                ->whereIn('id', $comboIds->all())->pluck('name', 'id');
        // One step SMALLER than the item rows: the cook cooks from the item, and reads the deal
        // only to group the plate. Never double width, so a long deal name cannot wrap to a stub.
        $dealScale = ['w' => 1, 'h' => 1];

        // Use stored quantity from payload when available; fall back to model quantity.
        $qtyOf = function ($line) use ($lineQuantities): float {
            $lineId = $line->line_id ?? $line->id ?? null;

            return $lineId && $lineQuantities->has((string) $lineId)
                ? (float) $lineQuantities->get((string) $lineId)
                : (float) $line->quantity;
        };

        // KOT-DEAL-HEADING-1: with the KOT layout switch ON, a deal prints its name ONCE — one step
        // taller than an item row, never wider — and its items for THIS station sit under it, one step
        // smaller and indented, with no rule between them and one rule after the deal. Plain items
        // print exactly as below. The switch reads OFF unless the KOT layout saved it ON (a missing
        // column reads OFF too), so every other ticket stays byte-for-byte what it was.
        if ($layout !== null && (bool) ($layout->show_deal_as_heading ?? false)) {
            $headScale = ['w' => $rowBig['w'], 'h' => min($rowBig['h'] + 1, 8)];
            $itemScale = ['w' => 1, 'h' => max($rowBig['h'] - 1, 1)];
            $indent = '    ';
            foreach (\App\Support\KotDealGroups::build($lines, $sale->lines, $comboNames, $qtyOf) as $entry) {
                if ($entry['kind'] === 'item') {
                    $out .= $this->kotItemRow($entry['line'], $qtyOf($entry['line']), $eventType, $rowBig, $dividers, $rule, $comboNames, $dealScale, $this->itemNoteOn($layout));

                    continue;
                }

                $head = ($eventType === 'addition' ? '(R) ' : '') . strtoupper($entry['name']);
                $headQty = $entry['qty'] !== null ? $this->quantity($entry['qty']) : '';
                $out .= $this->sized($this->qtyItemColumns($headQty, $head, $this->scaledWidth($headScale), $dividers), $headScale, true);

                foreach ($entry['lines'] as $line) {
                    $qty = $this->quantity($qtyOf($line)) . $this->unitSuffix($line->unit_code);
                    $rows = $this->qtyItemColumns($qty, strtoupper($line->product_name ?? ''), self::COLS_80MM - strlen($indent), $dividers);
                    $out .= $this->sized(preg_replace('/^/m', $indent, rtrim($rows, "\n")) . "\n", $itemScale, true);
                    if ($this->meaningfulVariant($line->variant_name, $line->product_name)) {
                        $out .= $this->subRow($indent . '    ' . $line->variant_name, $itemScale);
                    }
                    foreach ($this->lineModifiers($line) as $modifier) {
                        $out .= $this->subRow($indent . '    + ' . $modifier['name'], $itemScale);
                    }
                    if ($line->kitchen_note && $this->itemNoteOn($layout)) {
                        $out .= $this->subRow($indent . '    NOTE: ' . $line->kitchen_note, $itemScale, true);
                    }
                }
                $out .= $rule . "\n";   // one rule after the whole deal, none between its items
            }
        } else {
            foreach ($lines as $line) {
                if (($line->line_kind ?? 'standard') === 'combo_header') {
                    continue;
                }
                $out .= $this->kotItemRow($line, $qtyOf($line), $eventType, $rowBig, $dividers, $rule, $comboNames, $dealScale, $this->itemNoteOn($layout));
            }
        }

        // KOT-ORDER-NOTE-1: the kitchen's part of the note only (a website order's payment / address / map
        // stay off the KOT), and only when the layout's own switch is ON (owner: default OFF).
        $kitchenNote = $sale->kitchenNote();
        if ($kitchenNote !== null && $layout !== null && $layout->show_order_note === true) {
            $out .= $this->scaled('ORDER NOTE: ' . $kitchenNote, ['w' => 1, 'h' => $big['h']], true);
            $out .= $rule . "\n";
        }

        $footerText = trim((string) ($layout?->footer_text ?? ''));
        if ($footerText !== '') {
            $out .= str_repeat('-', 42) . "\n" . $this->center($footerText) . "\n";
        }
        // Branding on KOT only when the branch layout explicitly enables it (default OFF).
        if ($show('show_bingoo_branding', false)) {
            $out .= $this->brandingFooter();
        }

        // Minimal tail feed before the cut — the cutter feeds to its own position anyway, so extra
        // blank lines here just widen the gap between tickets.
        $out .= str_repeat('-', 42) . "\n";

        return $out . self::CUT;
    }

    /**
     * One KOT item row exactly as the ticket has always printed it: QTY | ITEM at the row scale, the
     * deal name under a deal's item (COMBO-KOT-DEAL-NAME-1), then variant, modifiers, the cook's note
     * and a rule. Nothing printed for a quantity of zero.
     */
    private function kotItemRow($line, float $qtyToPrint, string $eventType, array $rowBig, bool $dividers, string $rule, $comboNames, array $dealScale, bool $showNote = false): string
    {
        if ($qtyToPrint <= 0) {
            return '';
        }

        $runningPrefix = $eventType === 'addition' ? '(R) ' : '';
        $kotQty = $this->quantity($qtyToPrint) . $this->unitSuffix($line->unit_code);
        $name = $runningPrefix . strtoupper($line->product_name ?? '');

        // COLUMN approach — Qty | Item — with the name wrapping under its column. No price:
        // a kitchen ticket carries none. Rows use the item scale + optional divider line.
        $out = $this->sized($this->qtyItemColumns($kotQty, $name, $this->scaledWidth($rowBig), $dividers), $rowBig, true);

        // The deal this item belongs to, directly under its name — the column layout above is
        // untouched, this is one more sub-row of the kind variants and modifiers already use.
        if ($dealName = $comboNames[(int) ($line->combo_id ?? 0)] ?? null) {
            $out .= $this->subRow('  (' . $dealName . ')', $dealScale);
        }

        // Variant, modifiers and the cook's note stay one step below the item: always taller
        // than normal so they are readable, never double width, so they never wrap.
        $sub = ['w' => 1, 'h' => $rowBig['h']];
        if ($this->meaningfulVariant($line->variant_name, $line->product_name)) {
            $out .= $this->subRow('  ' . $line->variant_name, $sub);
        }
        foreach ($this->lineModifiers($line) as $modifier) {
            $out .= $this->subRow('  + ' . $modifier['name'], $sub);
        }
        if ($line->kitchen_note && $showNote) {
            $out .= $this->subRow('  NOTE: ' . $line->kitchen_note, $sub, true);
        }

        return $out . $rule . "\n";   // separator after each KOT item, so rows read as boxes
    }

    private function center(string $text, int $width = 42): string
    {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        $padding = max((int) floor(($width - mb_strlen($text)) / 2), 0);
        return str_repeat(' ', $padding) . $text;
    }

    private function columns(string $left, string $right, int $width = 42): string
    {
        $space = max($width - mb_strlen($left) - mb_strlen($right), 1);
        return $left . str_repeat(' ', $space) . $right;
    }

    /**
     * A receipt item row laid out in COLUMNS — Item | Qty | Rate | Amount — the way the client's
     * bill reads. The description column wraps within its width and the numeric columns stay
     * right-aligned on the first line; continuation lines carry only the wrapped name, so the
     * numbers never collide and a long name never squeezes them. 42 Font-A columns; the caller
     * applies height scaling. Pass rate/amount empty for a header or a no-price sub-row.
     */
    /** Multibyte-safe str_pad (product names may carry non-ASCII); pads on display width. */
    private function mbStrPad(string $s, int $len, string $pad = ' ', int $type = STR_PAD_RIGHT): string
    {
        $gap = $len - mb_strlen($s);
        if ($gap <= 0) {
            return $s;
        }
        $fill = str_repeat($pad, $gap);

        return $type === STR_PAD_LEFT ? $fill . $s : $s . $fill;
    }

    /**
     * Money for a receipt, WITHOUT a forced ".00" — a whole-rupee price prints "3,500", not
     * "3,500.00", so the numeric columns shrink and the item name gets the freed width. Genuine
     * paisa still print ("449.50"): nothing is rounded, only trailing zeros are dropped, so the
     * bill still adds up exactly.
     */
    private function money(float $v): string
    {
        return rtrim(rtrim(number_format($v, 2), '0'), '.');
    }

    /**
     * One item row of the receipt column table, with the numeric column WIDTHS passed in — the
     * caller measures the whole table's qty/rate/amount first and hands the widths here, so every
     * row lines up and the name column claims all the width the (now shorter) numbers don't use.
     */
    private function itemColumns(string $name, string $qty, string $rate, string $amount, int $nameW, int $qtyW, int $rateW, int $amountW, bool $dividers = false, string $indent = ''): string
    {
        // A `|` between columns when the layout asks for divider lines, otherwise a single space —
        // the widths were measured for the matching gap by receiptColumnWidths().
        // $indent (an add-on row under its item) is kept on the name and on every wrapped line; the
        // name is trimmed, so a leading space passed in $name would be lost.
        $sep = $dividers ? ' | ' : ' ';
        $lines = explode("\n", $this->wrap(trim($name), max($nameW - strlen($indent), 6)));
        $lines = array_map(fn ($l) => $indent . $l, $lines);
        $head = array_shift($lines);

        $row = $this->mbStrPad($head, $nameW) . $sep
             . $this->mbStrPad($qty, $qtyW, ' ', STR_PAD_LEFT) . $sep
             . $this->mbStrPad($rate, $rateW, ' ', STR_PAD_LEFT) . $sep
             . $this->mbStrPad($amount, $amountW, ' ', STR_PAD_LEFT);
        $out = rtrim($row) . "\n";
        foreach ($lines as $cont) {
            $out .= $cont . "\n";   // continuation: wrapped name only, numeric columns already set
        }

        return $out;
    }

    /**
     * Measure the numeric column widths a receipt's item table needs: the widest qty / rate /
     * amount across every row plus the header labels, so the columns are exactly as wide as the
     * data (a whole-rupee shop gets narrow numbers and a wide name column). Returns
     * [nameW, qtyW, rateW, amountW] summing (with 3 gaps) to $width.
     */
    private function receiptColumnWidths(array $rows, int $width, bool $dividers = false): array
    {
        $qtyW = mb_strlen('Qty');
        $rateW = mb_strlen('Rate');
        $amountW = mb_strlen('Amount');
        foreach ($rows as [$q, $r, $a]) {
            $qtyW = max($qtyW, mb_strlen($q));
            $rateW = max($rateW, mb_strlen($r));
            $amountW = max($amountW, mb_strlen($a));
        }
        // Three inter-column gaps, each ' | ' (3 chars) with dividers or ' ' (1 char) without —
        // reserve them here so the name column claims exactly the width that is left.
        $gaps = 3 * ($dividers ? 3 : 1);
        // Keep the name column readable even if a huge number appears; it wraps if it must.
        $nameW = max($width - $qtyW - $rateW - $amountW - $gaps, 8);

        return [$nameW, $qtyW, $rateW, $amountW];
    }

    /**
     * A KOT / Reminder item row in COLUMNS — Qty | Item — with NO price (kitchen tickets carry no
     * money). Qty sits in a narrow left column; the name wraps with a hanging indent so it reads
     * as a column even at double width.
     */
    private function qtyItemColumns(string $qty, string $name, int $width, bool $dividers = false): string
    {
        $sep = $dividers ? ' | ' : ' ';
        $sepLen = mb_strlen($sep);
        $qtyW = min(3, max(1, $width - 6));
        $nameW = max($width - $qtyW - $sepLen, 6);

        $lines = explode("\n", $this->wrap(trim($name), $nameW));
        $head = array_shift($lines);

        $out = $this->mbStrPad($qty, $qtyW, ' ', STR_PAD_LEFT) . $sep . $head . "\n";
        foreach ($lines as $cont) {
            $out .= str_repeat(' ', $qtyW + $sepLen) . $cont . "\n";   // hanging indent under the name column
        }

        return $out;
    }

    private function lineModifiers($line): array
    {
        $modifiers = $line->modifiers ?? [];

        if (is_string($modifiers)) {
            $decoded = json_decode($modifiers, true);
            $modifiers = is_array($decoded) ? $decoded : [];
        }

        if (!is_array($modifiers)) {
            return [];
        }

        return collect($modifiers)
            ->filter(fn ($modifier) => is_array($modifier) && !empty($modifier['name']))
            ->map(fn ($modifier) => [
                'name' => (string) $modifier['name'],
                'price_delta' => (float) ($modifier['price_delta'] ?? 0),
            ])
            ->values()
            ->all();
    }

    /**
     * One reminder item, already scaled and terminated with a newline.
     *
     * At normal width the quantity keeps its right-aligned column ("ITEM …… 2"). At double width
     * only 21 characters fit, so the count leads instead — the same trade the KOT makes.
     */
    private function reminderLine(array $line, bool $showRunning, ?array $scale = null, string $indent = '', bool $dividers = false): string
    {
        $scale ??= ['w' => 1, 'h' => 1];
        $quantity = (float) ($line['quantity'] ?? 0);
        $delta = (float) ($line['round_delta'] ?? 0);
        $prefix = $showRunning && $delta > 0 && abs($delta - $quantity) < 0.000001 ? '(R) ' : '';
        $suffix = $showRunning && $delta > 0 && $delta < $quantity
            ? ' (R +' . $this->quantity($delta) . ')'
            : '';
        $unit = $this->unitSuffix($line['unit_code'] ?? null);

        $qty = $this->quantity($quantity) . $unit;
        $name = $prefix . strtoupper((string) ($line['product_name'] ?? 'ITEM')) . $suffix;

        // Top-level items use the COLUMN approach — Qty | Item, matching the KOT (no price; a
        // reminder is non-fiscal). Indented rows (combo components) render as name-only sub-rows.
        if ($indent !== '') {
            return $this->subRow($indent . $qty . ' x ' . $name, $scale, true);
        }

        return $this->sized($this->qtyItemColumns($qty, $name, $this->scaledWidth($scale), $dividers), $scale, true);
    }

    private function quantity(float $quantity): string
    {
        return rtrim(rtrim(number_format($quantity, 3, '.', ''), '0'), '.');
    }

    private function formatTimestamp(string $timestamp, ?string $tz = null): string
    {
        try {
            $moment = \Carbon\Carbon::parse($timestamp);
            if ($tz) {
                $moment = $moment->timezone($tz);
            }
            return $moment->format('d/m/Y h:i A');
        } catch (\Throwable) {
            return $timestamp;
        }
    }

    /**
     * BILL-BARCODE-1 — the bill number ("BL20339") as the printer's own Code 128 barcode, centred, with the
     * number printed under it, so the billing counter scans the paper and the held order comes up. Only where
     * the layout switch is SAVED on (no layout row = off — never the $show() default of on).
     */
    private function billBarcode(SalesOrder $sale, $layout): string
    {
        if (! $layout || ! (bool) ($layout->show_bill_barcode ?? false) || ! $sale->id) {
            return '';
        }
        $data = '{B' . \App\Support\Code128::billCode((int) $sale->id);
        $module = ($layout->paper_size ?? '80mm') === '58mm' ? 2 : 3;

        return "\x1B\x61\x01"                         // centre
            . "\x1D\x48\x02" . "\x1D\x66\x00"         // the number printed under the bars, font A
            . "\x1D\x68" . chr(80)                    // 80 dots tall
            . "\x1D\x77" . chr($module)               // bar width
            . "\x1D\x6B\x49" . chr(strlen($data)) . $data . "\n"
            . "\x1B\x61\x00";                         // back to the left
    }
}
