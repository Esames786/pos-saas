# WEBSITE-ADDON-OWN-LINE-1 — a paid website add-on gets its own line / row, like the counter (7 Dec 2026)

## The ask

A restaurant tenant's dispatcher, 6 Dec, about a website delivery order: "Sauce separate hojaye to better ha web ke
orders pe. dispatcher ko confusion horhi ha". The bill read

    Singaporean Rice (Regular)   2  700  1,400
      + Extra Sauce (+100.00)

— the 700 already held the 100 sauce, and nothing said whether 2 rice came with 1 sauce or 2. At the counter the
cashier rings **Singaporean Sauce** as its own item. Owner: "dono same rakho" (website = POS), and "baqi b is tarhan
co related item/modifier pe b same masla ho to fix karlena". Then: build it fully, show a before/after from today's
real orders, deploy only after his yes.

## The rule

1. **Website order (layer 1).** In `WebsiteOrderService::resolveLines`, a PAID add-on (price_delta > 0) whose option
   is tied to an ACTIVE POS item (`modifiers.linked_product_id`) leaves the item and becomes that item's own
   `standard` line: qty = the item's qty, rate = the add-on price the customer saw. Same shape as the POS
   "Save as draft" (`HeldSaleController`) — proven in the test. Bill, KOT (the item's own category printer),
   item reports and stock then read exactly as the counter's sale. Free choices, untied add-ons and ties to an
   inactive item stay on the item. Deals keep their components; the add-on line follows the deal.
2. **Bill (layer 2).** A paid add-on still ON a line prints as its own row — `  + name  qty  rate  amount` — and the
   item row shows its own rate (unit − Σ add-ons). One rule, `App\Support\ReceiptAddonRows::forLine`, for the thermal
   bill (`EscPosPayloadService::receipt`) and the browser bill (`receipt.blade.php`). Item row + add-on rows always add
   back to `line_total`. If they would go negative (an override below its add-ons) the line prints exactly as before.
   Free choices and price cuts stay `+ name` labels.
3. **Modifier form:** one help line (English + Urdu) on the Linked Product column. No new screen, no Master switch.

## Impact (from the system map)

- **Tables:** read `modifiers` (linked_product_id), `products` (status, unit), `sales_order_lines` (modifiers JSON).
  Website checkout writes `sales_order_lines` as before (one more line when an add-on is tied). No migration.
- **Screens:** website checkout (storefront), thermal receipt + browser receipt / bill preview, modifier group form
  (help text). KOT code unchanged — a split add-on is an ordinary line and routes by its category.
- **Routes / permissions / switches:** none.
- **Who sees a difference (prod, last 30 days, read-only count):** only website bills with a paid add-on —
  44 of the restaurant's 11,005 bills; every other tenant 0; POS bills with a paid add-on: 0 on every tenant.
- **Edge package:** receipt renderer is shared; no Edge-specific path changed.

## Proof

- Before/after design from real production orders (read-only renders, nothing saved):
  https://claude.ai/artifact/5t1rbAKvUH3Ut3iWNnxXbk — sauce order, steak + Vegetable Rice, burger + Add Fries,
  the POS reference order, and three bills (POS steak + free side ×2, website rice + free Pepsi, POS rice + sauce)
  that are **byte-identical** before and after.
- `tests/MySql/WebsiteAddonOwnLineMySqlTest` — 6 tests, 52 assertions.
- Sabotage (one at a time, restored after each): S1 never split → red; S3 no bill rows → red; S4 no fallback →
  red; S5 row not indented → red. S2 "free choice split too" needs BOTH guards broken (the early `$paid` filter
  and the per-modifier check) — then red; either one alone is covered by the other.
- Related regression: 62 classes / 414 tests / 3,298 assertions green (printing, KOT, online ordering, POS,
  receipt, shift, reports). After the indent change: 10 receipt / print / KOT classes re-run — 55 tests / 704
  assertions green; after the comment clean-up, the new class + the two classes that render the modifier form —
  24 tests / 452 assertions green.

## Deploy, then data (owner's yes needed)

1. Merge `feat/website-addon-own-line-20261207` → production branch, push, `deploy.sh`, smoke.
2. Tie 4 website add-ons to their POS items (same price on both sides; all four are service items, stock not
   tracked): Extra Sauce → Singaporean Sauce · Extra Chicken Piece → Extra Chicken Pcs · Dinner Roll → Dinner
   Roll · Sizzling → Sizzling Charge. Save the 4 rows first; `consume_stock` stays 0.
3. Add Fries / Extra Cheese / Extra Fries / Vegetable Rice have no POS item → bill row only; the client can tie
   them later from the Modifier screen.
4. Live proof: the first website sauce order after the tie — its lines, bill and KOT.
