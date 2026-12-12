# Edge 0.9.3 — "offline always works": one bad record never blocks the rest (12 Dec 2026)

Owner's rule (12 Dec): *"no matter what happen offline should always work … avoid error transactions or highlight for later … but offline should always work"*.
So: a record the Branch Server cannot use is **set aside and shown on the status page**, everything else keeps working, and it is retried by itself.

Branch `feat/edge-0.9.3` (from production `618ac787`). Appliance release + small Cloud change. Install = the same attended wizard as 0.9.2.

## Impact (system map)

- Tables (appliance): `edge_sync_outbox` (lease_owner `backoff:` rows), `users` (default_branch_id / default_terminal_id on import), state file `state/authority.json` (+`switch_after_repair`), `state/returnable-skipped.json` (new file), `edge_operational_stock_baselines` (source_revision moved + `freshness_kind = carried_forward` only inside a Switch to Offline takeover), `edge_local_meta.authority_takeover_freshness` JSON (+`stock_carried_forward`).
- Tables (Cloud): none changed. Bootstrap users section only.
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

## To do

| # | Fix | Proof |
|---|---|---|
| 10 | Sandbox kit R5: close the offline shift before Return to Online (designed rule F11/OPEN_SHIFTS), so the countdown-without-Cloud and press-during-repair parts really start from standby | R5 run 12 Dec: a/heal parts proven, b/c never started from standby |

## Sandbox proof so far (fresh091-20261212-121536, production code fff7aead)

- Switch to Offline with the Cloud answering: **9 s** (first proof on 0.9.x).
- Self-repair while OFFLINE: rebuilt in ~2¾ min, stayed offline, the open shift kept.
- Return to Online refused while the offline shift is open — by design (close the offline shift with the cash count first).
- Not yet proven: countdown without Cloud; press during repair; 1,000 offline bills + MySQL wiped (R6 running).

## Owner-facing rules to tell

- **Return to Online:** first close the offline shift on each counter (count the cash), settle open tables and held bills. Until then the Branch Server keeps selling — nothing is lost.
- During a self-repair (2–3 min with internet) the Branch Server pages show "repairing itself"; a Switch to Offline pressed then is now remembered (after 0.9.3).
