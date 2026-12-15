# ESCPOS-URDU-WRAP-1 — Urdu text must reach the printer queue (15 Dec 2026)

## Ask
Owner, 15 Dec: "teekh hai fix kardo" — after the ITEM-NOTE-1 deploy check found Urdu text breaking thermal slips.

## What happened
- 15 Dec, 20:44–20:53 PKT: 16 × `SQLSTATE[HY000] 1366 Incorrect string value: '\xD9\x0A\xD8\xB1\xDB\x81...' for column 'raw_payload'`
  from `PrintJobService` (receipt). One delivery bill; the customer typed an Urdu name on the website. The cashier pressed
  print about 16 times; every receipt job was left with `raw_payload` NULL.
- Cause 1: the bill's customer line has a size set (RECEIPT-CUSTOMER-SIZE-1), so it goes through `scaled()`, which split
  paragraphs with `preg_split('/\R/')` without the `u` flag. In that mode `\R` also matches the byte 0x85, the second byte
  of the Urdu letter م (D9 85). The letter lost its second byte and a newline took its place → not valid UTF-8 → MySQL
  (strict) refused the update.
- Cause 2: `wordwrap()` counts bytes. An Urdu letter is two bytes, so a word longer than the line (a long Urdu word in an
  item name, an instruction, an address) was cut inside a letter — the same failure. On a KOT the job was saved with an
  EMPTY payload (proved in the test below), so the kitchen would get nothing.

## Change
`app/Services/Printing/EscPosPayloadService.php` only:
- New private `wrap()`: plain ASCII goes straight to `wordwrap()` (same bytes as before for every English slip). Other text:
  each different non-ASCII letter stands in for one byte (0x80–0xFF) while `wordwrap()` runs, so breaks and cuts happen at
  the same LETTER positions, then the letters are put back. Over 128 different letters in one paragraph → cut by letters.
  Invalid input is scrubbed first.
- `scaled()` splits on `\r\n|[\n\x0B\x0C\r]` (= `\R` without 0x85) and wraps with `wrap()`.
- `subRow()`, the variant-mix lines, and both item-name column builders wrap with `wrap()`.
- The other helpers (`center`, `columns`, `ThermalLayout`) were already `mb_*`-safe; `strtoupper()` touches ASCII only (PHP 8).

## Impact (system map)
- No table, column, route, screen or permission changes. Print paths only: KOT, bill, reminder, cancel KOT, reports.
- English text: byte-identical (unit test compares against `wordwrap()` for many strings, widths and break strings).
- A thermal printer still cannot draw Urdu letters — the gain is that the slip is stored and printed instead of failing.

## Tests
- `tests/Unit/Printing/EscPosTextWrapTest.php` (5): ASCII identical to `wordwrap()`; Urdu never cut inside a letter, every
  line fits, nothing lost; Urdu breaks at the same letter positions as English; scaled Urdu customer name whole; Urdu
  instruction under an item whole.
- `tests/MySql/EscPosUrduTextMySqlTest.php` (2), real queue paths, MySQL strict:
  - Urdu customer name + Urdu address on the bill at blank / 17 / 19 size → stored, valid UTF-8, whole.
  - Urdu item name + long Urdu instruction on a double-width KOT → stored, valid UTF-8, whole.
- Sabotage: on the old file the MySQL test reproduces the live error exactly (`1366 … '\xD9\x0A\xD8\xB1\xDB\x81...'`) and the
  KOT test gets an empty payload; the two unit tests on scaled/subRow fail (invalid UTF-8).
- Related: all `tests/Unit/Printing` + toggle integrity + direct-pay orchestrator (43; only the known pre-existing
  `EscPosReportPayloadTest` red), and the 62 MySQL test files that queue or build slips: 418 tests, all green.

## Rollout
Deploy; nothing to switch. Check the next Urdu-name website bill at Khatri.

## Deployment record (16 Dec 2026, ~00:04 PKT)

- Owner's word: "kardo deploy". Merge `72b105fe` (fix `a47961d8` + map `c712afbb`), pushed, origin == HEAD.
- `deploy.sh` exit 0, tenants ok=13, nothing to migrate (no schema change). No maintenance mode; PHP-FPM reload.
- Permissions: no role lost anything, no user lost a role. Smoke 13/13 tb_diff=0, neg_on_disallowed=0,
  department_negative=0. Log errors 54 → 54 (all 54 are this bug's 1366, the last two at 23:28 PKT before the deploy:
  a bill reprint of the same Urdu-name website order, jobs 187106/187107, stored with no raw payload).
- Live check (read-only, prod): job 187107 (that bill) rebuilt in memory with the new code: 1,141 bytes, valid UTF-8,
  both words of the Urdu customer name whole on the slip. The job row was not touched.
- Next: watch the next Urdu-name website bill and the first Urdu item instruction at that tenant (no new 1366 lines).
