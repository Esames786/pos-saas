# EDGE-DEALS-MENU-COPY-1 — deals in the Branch Server menu copy, and a returns copy that never blocks (12 Dec 2026)

Branch `fix/edge-deals-menu-copy` from production `39c25370`. Cloud-only change: no migration, no route, no view, no
Branch Server release. The installed Branch Server (0.9.2) receives the result through its normal config refresh.

## What was wrong (found 11 Dec 2026, 23:45 PKT, on the only paired branch)

After 0.9.2 the Branch Server still showed "Returnable sales: stale — nothing ever received". Its worker's last tick
(`edge:local:health --json` → `last_tick_outcome`) read:
`SQLSTATE[23000] 1452 Cannot add or update a child row: a foreign key constraint fails`.

Read-only probes on production showed two causes, both in `EdgeBootstrapService::buildSections` (the menu copy):

1. **All-branch deals never shipped.** The copy took `combos.branch_id = <branch>` only. Every deal of that tenant is
   "all branches" (`branch_id` NULL), so the Branch Server held **0 deals** — offline mode could not sell a single deal,
   while the Online POS (and the offline cashier code itself) offers `branch_id = <branch> OR NULL`.
2. **Hidden deal sides never shipped.** A deal shipped only if every component was a POS tile. Four sides (rice, grilled
   vegetables, chutney, pulao rice) are hidden from the grid (`is_pos_visible = 0`), so even branch-bound deals would
   have been dropped.

The returns copy (`EdgeReturnableSaleProjectionService`) mirrored every bill of the 14-day window. 260 of 6,623 bills
named those deals / sides; the appliance applies the package in ONE transaction with foreign keys ON, so the whole
package failed on every 20 s tick — 12.6 MB downloaded each time, nothing ever saved (since at least late November).

An all-tenant read-only check found two more latent failures of the same kind (any future pairing would have failed its
FIRST menu copy):
- a two-branch tenant files products under the OTHER branch's categories (27 + 70 products) — a product row pointing at a
  category the copy does not ship;
- a tenant has two retired deals in a retired (inactive) category.

## The rule now (one rule, `dealShipment()`, used by both the copy and `deliveredProductIdentities()`)

- **Deals:** this branch's AND the all-branch ones, any status (a retired deal still names old bills; the cashier views
  show active ones only). Watermark counts the same set, so an edit to an all-branch deal mints a revision.
- **Deal components:** every component product ships (bare row, `is_pos_visible` as it is — no tile), plus each
  component's own variant and the active variants of every component product. The offline cashier already loads
  components through its deal-component escape (same as Online, COMBO-COMPONENT-VISIBILITY).
- **Categories, FK-coherent:** active rows of the branch + shared tree (unchanged), PLUS any inactive row of that tree a
  shipped product / deal / printer mapping / category points at, with its parent chain (inactive → no pill). A row
  pointing at ANOTHER branch's category ships uncategorised: a product also hidden from the grid (the Online POS of that
  branch never shows it), a deal under the flat "Deals" pill, a category's parent link dropped, a printer mapping for it
  left out.
- **Returns copy guard:** a bill whose lines (or return lines) name a product / variant / deal outside
  `deliveredProductIdentities` — or no product — is left out of the population: watermark, cursor and package alike. It
  stays returnable Online and enters by itself (a new id in the next delta) once the menu copy holds what it names. One
  odd bill can no longer block the rest. (Tenders need no rule: the appliance skips an unknown method.)
- **A deal ships only when every component resolves** (product row exists; variant, if any, exists). The foreign keys make
  anything else impossible in normal use, but rows left behind with key checks off (seen in the shared test database) would
  otherwise fail the whole menu copy. Such a deal — and, through the guard above, its bills — is left out instead.

## Proof

- New tests (each FAILS on `39c25370`, passes on the fix; the orphan-deal parts also fail with only the guard removed —
  the refresh test then hits the exact 1452 on `combo_components`):
  - `EdgeConfigWatermarkMySqlTest::test_all_branch_deals_and_their_hidden_sides_are_shipped_delivered_and_watermarked`
  - `EdgeConfigRefreshMySqlTest::test_all_branch_deals_with_hidden_sides_and_foreign_categories_import_and_are_offered_offline`
    (real buildSections → real importer, FK ON → real offline cashier menu; on the old code: the exact 1452)
  - `EdgeReturnableDeltaHttpMySqlTest::test_a_bill_naming_what_the_appliance_does_not_hold_is_left_out_and_enters_once_it_is_held`
    (real pull: appliance client → Cloud controller → appliance apply; then the bill enters on a delta)
- Production, read-only, the NEW code loaded under probe class names, every tenant × branch (13 tenants, 22 branches):
  `fk_holes=0` (every FK between shipped sections resolves), `ids_equal=yes` (delivered ids == shipped sections, combos
  included), `leaked_lines=0` (no bill line in any population names an unheld id). Paired branch: 7 deals ship, 110
  products, population 6,634 bills — none left out. Re-run with the final (guarded) code at 02:00 PKT 12 Dec: same
  result, `bad=0`, population 6,655. Probe files removed from the server.
- Rehearsal on the laptop with that branch's REAL copies (exported read-only, deleted after) through the byte-identical
  0.9.2 appliance code (`git diff fdba31a9 39c25370 -- app/Services/Edge/ database/` = 0 lines), PHP `memory_limit=512M`
  as on the appliance:
  - menu copy rev 1 (today's) → rev 2 (new) through the refresh path, foreign keys ON: 1.5 s, 7 deals, 46 components;
  - ONE full returns-copy apply of the real 6,636-bill package (12.7 MB): 51 s on the laptop, peak 150 MB, 6,636 inserted,
    cursor + watermark stored (the next pulls are deltas);
  - the offline cashier menu from those rows offers all 7 deals with their items; 0 hidden sides on the grid.
  A long first save is safe: the tick budget only skips the areas AFTER it, the worker task has no time limit, the
  heartbeat runs on its own loop, and the config area always runs before the returnable area in a tick.
- Gate on the fix (final code, checksum-stable before/after): fast suites 762 tests — 6 failures, all pre-existing and
  outside this change (catering sidebar, a supplier closure, ESC/POS report, agent download ×2, rider reassignment);
  full MySQL suite 3,526 tests — 3,524 pass, 2 order-dependent errors on leftover rows of the shared test database
  (`EdgeLiveStateMirrorMySqlTest` tick test: an earlier class's open outbox row; `EdgeJournalMySqlTest` backup test: an
  earlier class's cancellation row). Both pass alone; the first reproduces with the same 15 preceding classes on the
  UNCHANGED `39c25370` code; the second never touches the changed classes.

## Deploy (after closing; owner's word)

Code-only: two Cloud service classes. `git pull` is enough (opcache `validate_timestamps=1, revalidate_freq=2`); no
fpm reload, so no in-flight request is cut.

1. Pre-checks: server clean (it is on `753c240b`, PAGE-EXPIRED-1 — login/website only, no overlap); local production
   checkout clean, origin == HEAD; the paired branch's shift closed and its heartbeat fresh.
2. Merge `fix/edge-deals-menu-copy` into the production branch (`Merge EDGE-DEALS-MENU-COPY-1: …`), tag
   `pre-deals-9a7699ea`, push; origin == HEAD.
3. Server: `git pull` as the deploy user, `git log -1` = the merge.
4. Watch (read-only): the paired branch's config revision advances; the appliance applies it (deals, sides, baseline
   cutover); the next returnable pull is one full package (~12.7 MB) that SAVES, then deltas (~44 KB) every change;
   Branch Server status page: "Returnable sales: current"; heartbeat never > 45 s; Online POS never fenced.
5. Rollback: `git checkout pre-deals-9a7699ea -- app/Services/Edge/EdgeBootstrapService.php
   app/Services/Edge/EdgeReturnableSaleProjectionService.php` + commit (fix forward). The appliance keeps the rows it
   received; an older copy simply stops naming them.

## Still open (not this change)

- 0.9.3 appliance: the returns-copy apply should also survive an unexpected FK on its own (skip + record the bill),
  `EdgeSystemTools::isElevated()` must require the Administrators SID (self-repair as LOCAL SERVICE), wizard hosts-line
  retry.

## Live — 12 Dec 2026, 03:49 PKT (owner: "tum khud karlena", given before sleeping)

- Production had moved twice since the fix branched (PAGE-EXPIRED-1, then ORDER-DAY-NO-1 live at ~01:57 PKT). Merged
  production `9a7699ea` into the fix (no overlap: neither touches the two changed classes); post-merge: both order-number
  test files, PageExpired, Edge tenant-migration upgrade (40), the three deal tests, EdgeLocalImport, EdgeLocalAuth —
  all green; Feature/Edge + Unit/Edge 575 green (1 skipped). System map rebuilt: no schema change (251/441/264/765).
- Merge `fff7aead` on the production branch, tag `pre-deals-9a7699ea`, origin == HEAD.
- Server: `git pull --ff-only` only (7fc1eba6 → fff7aead; no fpm reload, no migration, no cache step); both files lint.
  Sites 200; log errors since the deploy: 0.
- Live, read-only, through the deployed classes: the paired branch's config watermark changed (last minted revision 4421
  → the next accepted heartbeat mints a new one); delivered: 7 deals, 110 products.
- The paired Branch Server was already silent since 01:29 PKT — the whole shop goes offline at closing (the print agent too); the
  same nightly gap shows on 7, 8 and 9 Dec (~01:20–01:40 → ~11:00–11:30). So the appliance takes the new copy when the
  PC starts. A read-only watch records: new revision applied, one full returns pull (~12.7 MB) that saves, then small
  deltas.
