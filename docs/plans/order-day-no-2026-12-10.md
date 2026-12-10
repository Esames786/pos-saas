# ORDER-DAY-NO-1 — order number of the day (DI-129) on the KOT, bill and reminder

**Asked:** 10 Dec 2026, by a client who sent a photo of their old software's KOT with "DI-129" circled.
**Owner decisions (10 Dec, in chat):**
- Count restarts every day. Pakistan restaurants serve until 1–3 am, so the day turns at **06:00 business time**, by the clock, not by shift. A shift left open still gets DI-1 next morning.
- Each order type has its own count: **DI** Dine In, **TA** Takeaway, **DL** Delivery, **QS** Quick Sale. Website orders count in their own type.
- The number goes on the KOT (first and every addition), on the bill, and on the reminder.
- It is a new, extra number. The long receipt number (HS-… / SO-…) is unchanged, and the last-3-digit return search keeps working.
- There is one Edit Layout switch, "Order number of the day", on **every** layout (Bill, KOT, Reminder). It is **OFF by default**. After deploy it is turned on for **Khatri only**.
- Design approved from the before/after page (19 real slips from 9 Dec; only the number line differs): https://claude.ai/artifact/EFhHMFJL3g4TYex7dv8JDm

## Rules

| Case | What happens |
|---|---|
| New order (POS pay, POS hold, website) | Gets the next number for its branch + type + counting day, inside the order's own transaction |
| Recall / addition KOT / payment | Keeps its number |
| Split Bill child | Copies the parent's number (same check) |
| Order type changed after it was made | Keeps the number it was given |
| Cancelled order | Keeps its number; the number is never reused (gaps are fine) |
| Orders before deploy | No number; they print exactly as today |
| Switch OFF | The number is still given (so turning it on mid-day prints the right running number); nothing changes on paper |
| Branch Server (Edge) makes an order | No number until an Edge package carries this (Edge owner) |
| Deploy second (new code, old schema) | The allocator fails soft: the order is made without a number, without naming the new columns |

Counting day = (now in the branch business timezone − 6 h).date. Concurrency: one counter row per branch + type
(`order_day_counters`, unique), seeded for every branch by the migration. Allocation locks that one existing row
(`SELECT … FOR UPDATE`, then an update), so two counters wait their turn. There are no gap locks and so no deadlock
on the first order of the day. A new day is "row's number_day ≠ today → 1".

## Impact (system map, 10 Dec)

**Tables**
- `sales_orders`: two new nullable columns, `day_no` and `day_no_date`, plus an index on `day_no`. They are added at the table end, so MySQL 8 adds them INSTANT. 173 routes read this table; only the four writers below name the new columns.
- `receipt_layout_settings`: new `show_day_no` BOOLEAN DEFAULT 0. 94 routes read this table; the switch is read null-safe everywhere.
- `order_day_counters`: new table, cloud writer only.

**Writers (all four inside their existing transaction)**
- `tenant.pos.store`: SalesOrderController direct pay. A new order only; a recalled order keeps its number.
- `tenant.held-sales.store`: HeldSaleController, new hold.
- The website checkout: WebsiteOrderService.
- `tenant.sales-orders.split-bill.store`: SplitBillController copies the parent's number.

**Readers that print the number**
- EscPosPayloadService: `kot()`, `receipt()` and `buildReminder()`.
- The `documents/kot`, `receipt` and `reminder` Blades.
- PrintJobService reminder payload and its layout snapshot.
- Layout preview (`tenant.printing.layouts.preview`): shows a sample DI-129 when the order has none.

**Return search**
- `SaleLookupController` (sales-returns select box) also matches `day_no`.
- A sale that has a number shows it first in its line: `DI-60 — HS-… — branch — total (date)`.

**Edit Layout screen**
- The `_form` label.
- The `index` `supported.receipt`, `supported.kot` and `supported.reminder` lists.
- TOGGLE_FIELDS.
- The store "newer switch" loop: an unticked switch is written only when it clears a saved value.

**Edge**
- The manifest entry is EDGE_SCHEMA_SAFE, with an upgrade test.
- The bootstrap column list is unchanged (`show_day_no` is not replicated yet, same reasoning as `show_cancel_cross`).
- LiveStateService, EdgeReturnableSaleCacheService and EdgeInboundSaleIngestionService all use explicit column lists. They are untouched.

**Tests**
- New: `tests/MySql/OrderDayNumberMySqlTest.php`.
- Changed: `EdgeTenantMigrationUpgradeMySqlTest::test_order_day_numbers_upgrade_an_older_appliance`.
- Suites to re-run: printing / layout / POS hold+pay / split / website / returns lookup / toggle integrity / Edge manifest.

## After deploy
1. Back up Khatri's three layout rows (receipt, kot, reminder) to the laptop.
2. Set `show_day_no = 1` on Khatri's rows only.
3. Live proof: the next real Khatri KOT + bill carry the same DI-/TA- number. The other tenants' slips are unchanged.
