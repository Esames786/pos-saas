# Edge 0.9.3 — "offline always works": one bad record never blocks the rest (12 Dec 2026)

Owner's rule (12 Dec): *"no matter what happen offline should always work … avoid error transactions or highlight for later … but offline should always work"*.
So: a record the Branch Server cannot use is **set aside and shown on the status page**, everything else keeps working, and it is retried by itself.

Branch `feat/edge-0.9.3` (from production `618ac787`). Appliance release + small Cloud change. Install = the same attended wizard as 0.9.2.

## Impact (system map)

- Tables (appliance): `edge_sync_outbox` (lease_owner `backoff:` rows), `users` (default_branch_id / default_terminal_id on import), state file `state/authority.json` (+`switch_after_repair`), `state/returnable-skipped.json` (new file), `edge_operational_stock_baselines` / `_balances` / `_movements` (source_revision moved + `freshness_kind = carried_forward` only inside a Switch to Offline takeover; the last accepted position restored from the backup in standby when the rebuilt database has none), `edge_local_meta.authority_takeover_freshness` JSON (+`stock_carried_forward`). `edge_sync_outbox` read only by the reconciliation (every open row + newest 200 acknowledged, chunks of 200) → `edge_local_meta.reconcile_clean_at` (Return to Online).
- Tables (Cloud): none changed. Bootstrap users section only; `tenant:reset-transactions` now wipes `order_day_counters`; sale ingestion of an adopted order with no creator (website orders) fills `sales_orders.created_by_user_id` with the offline cashier, and `stock_ledgers` / journal / cash-bank rows never get user 0.
- Screens: Branch Server status page `/edge/local/pos/health` (Sync card "Waiting to retry"; returns-copy note); repair notice (login layout). No new screen.
- Tests: `EdgeOfflineSwitchMySqlTest`, `EdgeHandbackOrchestratorHttpMySqlTest`, `EdgeSyncSenderMySqlTest`, `EdgeApplianceHealthMySqlTest`, `EdgeReturnableDeltaHttpMySqlTest`, `EdgeSelfHealServiceTest`, `EdgeSystemToolsTest`, wizard hosts/MySQL check tests, + new ones below.

## Done (commits on feat/edge-0.9.3)

| # | Fix | Why |
|---|---|---|
| 1 | Self-repair asks the SYSTEM helper when it is not an administrator (`isElevated` needs Administrators group, not only integrity) | Sandbox R2: LOCAL SERVICE has System integrity, so it tried to start MySQL itself and Windows refused |
| 2 | Returns copy: each Online bill stored on its own; one that fails is skipped, named on the status page, retried by a full pull after 60 min / 6 h | 12 Dec: one bill with a deal item the Branch Server did not have refused the whole 12 MB copy every 20 s since late November |
| 3 | Wizard: a hosts-file hiccup is a warning, never a roll-back of the whole install; the file is never wiped | |
| 4 | Wizard: no misleading MySQL WARN on an update | |
| 5 | Self-repair never rebuilds when it cannot tell whether MySQL runs (UNKNOWN) | Sandbox: that is how MySQL was left down |
| 6 | Offline bills to the Cloud: one bill the Cloud does not accept steps aside (1, 2, 4 … 15 min), the bills behind it go at once; status page shows "Waiting to retry" + the Cloud's reason (`7b7f572a`) | queue was oldest-first: one refused bill held up every bill behind it |
| 7 | Switch to Offline pressed **during a repair** is kept (state file) and done by itself after the repair, for the same person, after the same checks as the button; dropped after 45 min (`1d60806c`) | plan W5 promised it; Sandbox R5c: the press got 503 and was lost (14 presses) |
| 8 | Menu copy: a user whose default branch is another branch, or whose default counter is not an active counter of this branch, no longer breaks the copy — Cloud ships this branch / no counter, appliance normalises the same (`7d61423b`). **Cloud part needs a production deploy** to protect 0.9.2 appliances. | FK 1452 on `users`; production today: 0 such users (13 shops, 22 branches, 52 users) — latent |
| 9 | Stock position after a menu change when the internet is gone: online the switch waits up to 5 min for the Cloud cutover (as before); offline — or after those 5 min — it goes on with the **last stock position**, carried to the new menu revision (same row, `freshness_kind = carried_forward`), shown as a warning and recorded in the takeover audit (`carry_stock_forward`, `stock_carried_forward`). Back in standby the normal stock refresh replaces it with the Cloud position (watermark differs). Never carried: no stock position at all (first install) — that stays the one human action. Known limit: a product added in that last menu change has no stock line → offline it starts at 0, refused only if the branch disallows negative stock. | a menu change just before the internet died left STOCK_AUTHORITY_READY false for good → Switch to Offline blocked |
| 11 | Stock position after a repair with **no internet**: in standby the restore re-pulled every operational table from the Cloud, the stock position too — with no internet there was none, so Switch to Offline waited ("no stock position yet"). Now the binding's last ACCEPTED position (balances + movements) comes back from the hourly backup (or, after a live capture, from the newest backup) — only when the rebuilt database has none, never a second accepted row, never another binding's. The standby refresh replaces it when the Cloud answers. | Sandbox R4 12 Dec: healed alone in 5 min, PINs ok, then the switch waited 7 min for the internet |
| 13 | **Website order paid offline** (Cloud): a website order is held online with NO creator (every one on production: Khatri 45 in 60 days, Kashif Food 490). Adopted and paid offline, the Cloud posted its stock as user 0 → the foreign key refused the stock row → answered "not enough stock" → retried forever → Return to Online blocked. Now it takes the offline cashier as creator (an existing creator is kept); user 0 is never passed; a database refusal while posting stock is `STOCK_POST_FAILED` (temporary), not a shortage. **Cloud side → production deploy.** `9a8c4ecc` | Sandbox R5 12 Dec (2 adopted held bills settled offline, OUTBOX_PENDING for 35 min); reproduced locally; new test fails on the old code with the same symptom |
| 12 | `tenant:reset-transactions`: `order_day_counters` (ORDER-DAY-NO-1) is wiped with its orders — it was unclassified, so the fail-closed reset refused to run on every tenant since 7fc1eba6 (nothing deleted). **Cloud side → production deploy.** | full MySQL suite 12 Dec: 4 reset tests red |
| 14 | **More than 200 offline bills → Return to Online blocked** (appliance): the reconciliation asked the Cloud about the newest 200 outbox rows only (the Cloud answers at most 200 per call) but judged EVERY row — each older acknowledged bill looked "missing on the Cloud", so `reconcile_clean_at` never got set and Return to Online stayed on RECONCILIATION_NOT_CLEAN for ever, while every bill was on the Cloud. Now it asks about every open row (oldest 800) plus the newest 200 acknowledged, in chunks of 200, and judges only the rows it asked about. | Sandbox R6 all-20261212-215740: 1000/1000 on the Cloud exactly once, outbox 0 open, Cloud 0 open, still RECONCILIATION_NOT_CLEAN for 20 min; new test (230 bills) fails on the old code with local_ack_cloud_missing 30, passes on the fix |
| 15 | **Workers not back after a REAL power cut** (appliance): after a real restart the authority worker and the print worker started at boot and ended at once with exit 0 (a duplicate-start refusal while the old worker's heartbeat still looked fresh). They had only a boot trigger, and "restart on failure" acts only on a non-zero exit, so nothing started them until the next boot: no automatic Switch to Offline, no cache refresh, no offline printing (the heartbeat loop kept running, so no fence). Now every continuous process (web, print, authority, heartbeat loop, LAN gateway, SYSTEM helper) has a keep-alive: started again every 2 min (heartbeat loop 1 min) when it has ended; IgnoreNew = no-op while it runs; a stopped + disabled task (update, repair) never fires. | Sandbox R3r all-20261213-014623: ready 676 s after boot, "Authority/heartbeat worker is not running", tasks Ready with last result 0; new trigger + plan tests fail on the old code |

## To do

| # | Fix | Proof |
|---|---|---|
| 10 | ✅ kit done 12 Dec evening (settle held bills + close tables; R2 pauses the self-heal and samples every 2 s — R2 PASSED: Cloud saw sick 15 s after the stop; old-wizard hosts line seeded; outbox + Cloud registry dumped when Return to Online stays blocked). Rerun R5/R6/R3 on a package with fix 13. Was: Sandbox kit: before Return to Online also settle the held bills and the open table carried over from the Cloud (OPEN_TABLES / HELD_CHECKS are designed blockers), so R6 and R3 end in standby; R2: sample the appliance every 2 s around the MySQL stop and keep its own log | run all-20261212-144526: R6 back_to_standby false (1 table + 2 held bills), R3 knock-on (still local_active), R2 MySQL back before a 20 s beat saw it down |

## Sandbox proof on the released package (all-20261213-043519, branch 40195d1a — fixes 1–15): ALL 13 PASS

| Drill | Result |
|---|---|
| prereqs, test Cloud, fresh 0.9.0 install, R1 update 0.9.0 → 0.9.3 over a corrupt database, 0.9.1 path | PASS |
| R2 MySQL crash + stop | PASS |
| R7 Detach / Re-attach | PASS |
| R8 email alert | PASS (854 s) |
| R5 Switch to Offline (with Cloud, no Cloud, during a repair) | PASS |
| R4 data folder deleted, no internet | PASS |
| R6 1,000 offline bills, MySQL wiped while offline | PASS — 1000/1000 on the Cloud, 0 duplicates, healed alone in 301 s, back to standby (fix 14 proven) |
| R3 power cut while writing | PASS — ready 76 s |
| R3r real restart | PASS — STANDBY_READY 108 s after boot, authority + print workers running (fix 15 proven) |

Gate on 40195d1a (worktree frozen, fingerprint unchanged start to end): fast set 772 tests, only the 6 known unrelated failures; MySQL 3,562 tests, only the known order-dependent pair (EdgeJournal, EdgeLiveStateMirror), both OK alone.
Release: `BingooEdge-0.9.3-edge.zip` 161,473,523 bytes, sha256 `a1e22253f980e835ff551935edd28fa19fa33828f91f44220474b63873f03af6`, built from 40195d1a with the release key; audit, signature and checksums OK. The production merge below adds only Cloud-side files (KK-ASKS), so the package needs no rebuild.

## Deployment record — 13 Dec 2026 ~07:40 PKT (owner asleep; his word: "dont ask me anything you do it for self")

- Production 8a6246ec (KK-ASKS-20261213) merged into the branch first: `45b89482`; reset command = production's version (fix 12 superseded, same `order_day_counters` line); targeted tests OK (CateringDocumentSameLines 3, CateringTenantReset 5, TenantResetFailClosed 3, PurchaseRevision 13, OrderDayNumber 5, EdgeInboundSaleIngestion 14, EdgeContinuityMergeHttp 15; Edge Unit+Feature 585).
- Before: no sales touched in 30 min on any tenant, 0 open shifts at Khatri / Kashif Food; smoke 13 tenants tb_diff 0, neg_on_disallowed 0, department_negative 0.
- `Merge EDGE-093-OFFLINE-ALWAYS-1` = `5655b07b`, pushed (origin == HEAD). Server: rollback tag `pre-e093-44e03804`, `git pull --ff-only`, view:clear + view:cache. No migration, route or config file in the change.
- After: smoke identical to before (incl. every role's permission count), 0 new errors in the log, bingoopos.com + 3 shop logins 200. The 16 log errors at 00:00 UTC (`pos_tenant_kashifkitchen.jobs` missing) are older than the deploy.
- Kashif Food: `plan_modules` id 160 (plan 12, module offline_edge) 0 → 1. Every tenant checked through the real access service before/after: only kashiffood changed (module_disabled → module_enabled). KF Owner has the screen + security permissions.
- Download page: new private folder `public/edge-dl/<token>/` (token kept in `D:\BingooEdgeRelease-093\upload-token.txt`, not in git), zip sha256 checked on the server. Guide adds: Kashif Food users need an employee code first (6 of 7 have none; offline login = code + PIN).
- Rollback: `git reset --hard pre-e093-44e03804` on the server (Cloud), `plan_modules` id 160 back to 0.

## Sandbox proof on the 0.9.3 package (all-20261212-215740, branch 84600e6e — fixes 1–13, before fix 14)

| Drill | Result |
|---|---|
| R1 update 0.9.0 → 0.9.3 over a corrupt database | PASS |
| R2 MySQL crash + stop | PASS — the Cloud saw "sick" 15 s after the stop, heartbeats ≤ 22 s, never fenced |
| R5 Switch to Offline | PASS — cooperative 6 s (2 held Cloud bills settled offline, accepted, back online in 22 s); countdown with no Cloud 144 s; pressed during a repair: one press |
| R4 data folder deleted, no internet | PASS — healed with nobody in 337 s, switch in 3 s (stock position from the backup, fix 11), back online |
| R6 1,000 offline bills, MySQL wiped while offline | 1000/1000 on the Cloud exactly once, healed alone in 311 s, PINs ok; FAIL only back_to_standby → fix 14 |
| R3 power cut while writing | 51,021/51,021 committed rows kept, CHECK TABLE 219/219 ok; FAIL knock-on (still local_active from R6) |
| R7 Detach / Re-attach | PASS |
| R8 email alert | PASS |

## Sandbox proof on the 0.9.3 package (all-20261212-144526, branch 20ddd38f — before fixes 9 and 11)

| Drill | Result |
|---|---|
| R1 update 0.9.0 → 0.9.3 over a corrupt database | PASS |
| R2 MySQL crash + stop | heartbeats ≤ 24 s, never fenced, Windows restarted MySQL in 8 s, MySQL back by itself; FAIL only on "Cloud saw sick" (MySQL came back before a beat saw it down — kit) |
| R5 Switch to Offline | PASS — cooperative 6 s; countdown with no Cloud 142 s by itself; pressed during a repair: ONE press, kept, done after the repair; back online each time |
| R4 data folder deleted, no internet | healed with nobody in 5 min from the kept snapshot + journal, PINs ok, no takeover without a press; FAIL: the switch then waited for the internet (no stock position) → fix 11 |
| R6 1,000 offline bills, MySQL wiped while offline | every bill on the Cloud exactly once (1000/1000, dup 0), healed with nobody in 5 min (isElevated fix proven), PINs ok; FAIL only back_to_standby (kit, item 10) |
| R3 power cut while writing | all 29,939 committed rows kept, CHECK TABLE 219/219 ok; FAIL knock-on (still local_active from R6) |
| R7 Detach / Re-attach | PASS |
| R8 email alert | PASS |

## Earlier Sandbox proof (fresh091-20261212-121536, production code fff7aead)

- Switch to Offline with the Cloud answering: **9 s** (first proof on 0.9.x).
- Self-repair while OFFLINE: rebuilt in ~2¾ min, stayed offline, the open shift kept.
- Return to Online refused while the offline shift is open — by design (close the offline shift with the cash count first).

## Owner-facing rules to tell

- **Return to Online:** first close the offline shift on each counter (count the cash), settle open tables and held bills. Until then the Branch Server keeps selling — nothing is lost.
- During a self-repair (2–3 min with internet) the Branch Server pages show "repairing itself"; a Switch to Offline pressed then is now remembered (after 0.9.3).
