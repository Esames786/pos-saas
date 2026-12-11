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

## Deployment record (12 Dec 2026, ~01:57 PKT, after Khatri closed)

- Owner's word: "khatri close hai ab tum bahlay kot wala kam tested hai to live kardo".
- Branch merged with production first (2a0dcc0c: E10-HEAL Cloud side + PAGE-EXPIRED-1). Conflicts only in the Edge
  migration manifest (both entries kept, count 241 → 242), its test, and the system map (rebuilt from a clean DB:
  251 tables / 441 FKs / 264 links / 765 screens, +order_day_counters only).
- Tests on the merged branch: Feature/Edge 281 green (1 skipped), Unit/Edge 294 green, MySQL 193 green (1 skipped):
  both order-number files, Edge migration gate + upgrade, every MySQL test the E10 / PAGE-EXPIRED work touched,
  website storefront.
- Live: merge `7fc1eba6`, origin == HEAD, `deploy.sh` exit 0, tenants ok=13. Migration on 13/13 tenants
  (counters seeded per branch × 4 types; no order numbered, every switch OFF).
- Permissions: no role lost anything, no user lost a role. Smoke 13/13 tb_diff=0, neg_on_disallowed=0,
  department_negative=0. Log errors 32 → 32 (the old KK `jobs` table error, nothing new).
- Khatri switch ON: layout rows #1 KOT, #2 receipt, #3 reminder (branch 1) show_day_no 0 → 1, 20:57:37 UTC.
  Backup of the three rows on the laptop (sha256 3cb7f998…c31c9f). No other tenant row is ON.
- Live proof (inside a tenant transaction that was rolled back; counters and the order unchanged after):
  allocate at 01:58 PKT → DI-1 for business day 11 Dec (before 06:00 counts as the night before).
  Khatri order HS-20261211192915-874 printed through production code with DI-1: KOT gains exactly one line
  ("DI-1" under DINE IN), bill gains exactly one line ("Order No: DI-1" above Receipt); nothing else moved.
- Edge: the Branch Server's last call was 01:29 PKT (the whole shop went offline at closing, print agent too —
  before the deploy). The layout rows it will refresh do not name show_day_no (bootstrap list unchanged).
- Open: check Khatri's first real KOT + bill of 12 Dec (expected DI-1 / TA-1 from the first order after opening).
