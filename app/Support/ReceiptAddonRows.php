<?php

namespace App\Support;

/**
 * WEBSITE-ADDON-OWN-LINE-1 — a PAID add-on on the bill gets its own row: its own qty, rate and amount.
 *
 * A restaurant's dispatcher (6 Dec 2026), website order: "Singaporean Rice (Regular)  2  700  1,400" with
 * "+ Extra Sauce (+100.00)" under it. The 700 already held the 100 sauce, and nothing said whether the 2 rice
 * came with 1 sauce or 2 — so the packer guessed. Now:
 *
 *     Singaporean Rice (Regular)   2   600   1,200
 *       + Extra Sauce              2   100     200
 *
 * Same money, same line_total (item row + add-on rows always add back to it), one rule for the thermal bill
 * (EscPosPayloadService) and the browser bill (receipt.blade.php) so the two papers never disagree.
 *
 * A FREE choice (Pepsi, steak side — price 0) stays a "+ name" label under the item, as before; so does a
 * price CUT (negative). A line whose prices don't add up (an override below its add-ons) prints exactly as
 * before — never a negative row on a customer's bill.
 */
final class ReceiptAddonRows
{
    /**
     * @return array{rate: float, amount: float,
     *               labels: list<array{name: string, price_delta: float}>,
     *               rows: list<array{name: string, qty: float, rate: float, amount: float}>}
     */
    public static function forLine(object $line): array
    {
        $qty = (float) ($line->quantity ?? 0);
        $unit = (float) ($line->unit_price ?? 0);
        $total = (float) ($line->line_total ?? 0);
        $modifiers = self::modifiers($line->modifiers ?? []);

        $labels = [];
        $rows = [];
        $rowsRate = 0.0;
        $rowsAmount = 0.0;
        foreach ($modifiers as $m) {
            if ($m['price_delta'] > 0 && $qty > 0) {
                $amount = round($qty * $m['price_delta'], 2);
                $rows[] = ['name' => $m['name'], 'qty' => $qty, 'rate' => $m['price_delta'], 'amount' => $amount];
                $rowsRate += $m['price_delta'];
                $rowsAmount += $amount;
            } else {
                $labels[] = $m;
            }
        }

        $rate = round($unit - $rowsRate, 2);
        $amount = round($total - $rowsAmount, 2);
        if ($rows !== [] && ($rate < 0 || $amount < 0)) {
            return ['rate' => $unit, 'amount' => $total, 'labels' => $modifiers, 'rows' => []];
        }

        return ['rate' => $rows === [] ? $unit : $rate, 'amount' => $rows === [] ? $total : $amount, 'labels' => $labels, 'rows' => $rows];
    }

    /** @return list<array{name: string, price_delta: float}> */
    private static function modifiers(mixed $modifiers): array
    {
        if (is_string($modifiers)) {
            $decoded = json_decode($modifiers, true);
            $modifiers = is_array($decoded) ? $decoded : [];
        }
        if (! is_array($modifiers)) {
            return [];
        }

        $out = [];
        foreach ($modifiers as $m) {
            if (is_array($m) && ! empty($m['name'])) {
                $out[] = ['name' => (string) $m['name'], 'price_delta' => round((float) ($m['price_delta'] ?? 0), 2)];
            }
        }

        return $out;
    }
}
