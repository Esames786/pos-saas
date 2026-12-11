# Branch Server that heals itself, and a Switch to Offline that always works (10 Dec 2026)

## Owner decisions (10 Dec, his words)

- "offline to har halat mai on hona chahye irrespective sql issue ya any"
- "tumhain esa solution lana hai k auto sub teekh chale or offline kabhe b on karrain to hogae kisi error ki waja na bane"
- "ye pakistan hai yahana achnak light b chali jati hai": sudden power cuts are normal and must be survived.
- "pc on karne ke baad foran theek ho jaye", with no PowerShell, everything from inside Bingoo, and no new screen.
- **Email alert: parked** ("the email server not working ignore"). The platform SMTP has failed with 535 since 17 Nov. The alert comes back once mail works.
- **The repair needs no backup copy** ("offline mode aj tak on nhi howa"). Khatri has never sold offline, so the appliance holds no sale the Cloud lacks. The old data folder is only renamed and kept aside.
- **One install fixes everything:**
  - "bs mai new agent install karon porana repacce ho or sub teekh hoajana chahye";
  - "offline mode wapsi install karna ho ya agent karna ho jo b zaorri ho karwandena".
  
  So there is **no separate manual repair tonight**. The 0.9.1 package's install-over-the-old step finds the broken database and rebuilds it (W3), then installs every fix.
  - Until then, Khatri sells on the Cloud as now: lease released, `BingooEdgeAuthorityWorker` disabled.
  - Khatri has no offline fallback in that window.
  - The Online Print Agent on the same PC is not part of this and is not touched.

Readers: the owner and the engineers who build and install this. The incident record is the POS session's handover, "Khatri Branch Server: local DB corrupt, Cloud POS paused (10 Dec 2026)". Times are PKT unless marked UTC.

## 1. Why 10 Dec stopped the Online POS for 34 minutes

| # | Root cause in 0.9.0 | Where |
|---|---|---|
| C1 | **The heartbeat cannot be sent without the local DB.** `seq` and `edge_state` live in `edge_local_meta`. When MySQL died the worker sat in `waitForDatabase` (180 s, then exit and restart) and sent nothing. The Cloud fenced at 120 s. | `EdgeAuthorityService::heartbeat` :54-108; `EdgeLocalAuthorityWorkerCommand` :55, :92-117; `EdgeWorkerDatabaseLoss` |
| C2 | **The heartbeat waits behind heavy work.** One tick runs the heartbeat, then config, baseline, returnable, supplier finance, purchase return and live state in series. The HTTP timeouts alone add up to about 295 s, more than the 120 s lease. The 11:46 → 11:51 UTC gap (4 m 43 s) happened with no fault. | `EdgeAuthorityTick` :35-63; `EdgeStandbyFreshnessService` :44-130 |
| C3 | **The returns copy rewrites the same table all day.** `returnable/refresh` returns the full package (about 11.9 MB at Khatri) on almost every trading tick. It updates every mirror row with `updated_at=now()` and never prunes. The constant writes land on `sales_orders`, the table that broke. | `EdgeReturnableSaleCacheService` :44-86, :221-392; `EdgeReturnableSaleProjectionService` :51-178 |
| C4 | **Nothing repairs.** There is no integrity check (`edge:local:health` only runs `select version()`), no rebuild command, and no restart policy on the MySQL service. The hourly backup reads the broken table too. Restore is all-or-nothing and deletes outbox rows written after the backup. | `EdgeApplianceHealthService` :117-150; `EdgeBackupService`; `EdgeRestoreService` :77-100; `BingooEdgeWizard.psm1` :624-627 |
| C5 | **Power.** Pages carry LSNs newer than the redo log, which means lost writes. The Khatri kit sets `innodb_flush_log_at_trx_commit=1`, and doublewrite defaults to ON. The likely cause is a power cut or hard switch-off with the disk write cache. To be confirmed tonight from Khatri's real `my.ini` and the Windows System log. | handover §2 |
| C6 | **Switch to Offline fails on any of 9 checks**, and fails with an error. | `EdgeAuthorityService::gates` :145-166, `takeOver` :183-215 |

## 2. What the owner gets: acceptance rules

- **P1** While the PC is on, the Cloud hears from it at least every 30 s, whatever state its database is in.
- **P2** A sick Branch Server never stops the Online POS. It says "sick, cannot take over", and the Cloud keeps selling.
- **P3** After a power cut the PC switches itself on. Within about 5 minutes the Branch Server has checked its database, repaired it if needed, and is ready. No person and no PowerShell are involved.
- **P4** Pressing **Switch to Offline never ends in an error for a reason the system can fix.**
  - With internet: it switches at once.
  - With no internet: it shows a countdown and switches by itself at the safe moment. Nobody presses again.
- **P5** No offline sale and no PIN is ever lost, even if MySQL is completely destroyed.
- **Honest limits:**
  - A PC with no electricity, or dead hardware, cannot run offline. That needs a UPS or a second PC.
  - True silence (PC off) still pauses the Online POS, because that is the split-sale safety rule. The owner's Detach button reopens it in one click.

## 3. Design

### W1. A heartbeat that never goes silent (appliance) — fixes C1, C2

- **New task `BingooEdgeHeartbeat`** runs `edge:local:heartbeat-loop` on its own fixed 20 s clock. It does nothing else: no pulls and no takeover.
- **It reads authority state from a small file, not the DB:**
  - `<DataRoot>\state\authority.json`, holding binding, `edge_state`, seq, last ack and lease TTL. It is written atomically with temp, flush and rename.
  - The authority worker updates it on every change.
  - Takeover writes the file before selling starts.
  - If the file is missing, the loop sends nothing. That is only true on a fresh install, where nothing was ever taken over.
- **It probes the DB with a 2 s timeout** (connect, `SELECT 1`, then a write to a probe table). The result goes into a new optional `health` block: `{db: ok|down|corrupt|healing, can_take_over, reason, since}`.
  - Today's Cloud validates only `seq` and `edge_state` and ignores extra fields, so a 0.9.1 appliance works with the current Cloud.
  - A `standby` beat already renews a cloud-held lease (`EdgeAuthorityLeaseService` :78-89). **P2 holds from the first appliance release, even before the Cloud change.**
- **seq:** the file is the source. On `STALE_HEARTBEAT` the loop adopts the Cloud's seq, as the worker does today (:74-78).
- **The authority worker stops heartbeating.** Its pulls get shorter timeouts and a per-tick time budget. A slow pull can no longer delay the lease.

### W2. Fewer writes (appliance + Cloud) — fixes C3

- `returnable/refresh` gains `since=<cursor>`, which returns only sales changed after the cursor. A Cloud without it still returns the full package.
- Unchanged rows are not rewritten.
- Rows that leave the 14-day / 200-sale window are pruned.
- **Result:** most ticks write nothing, which cuts the chance that a power cut lands mid-write.

### W3. Self-heal on PC start and on crash (appliance) — fixes C4

- **Startup task `BingooEdgeSelfHeal` (LOCAL SERVICE) plus the one SYSTEM task `BingooEdgeSelfHealHelper`.** The self-heal runs at startup and every 2 minutes; the heartbeat loop also triggers it on a MySQL crash loop (2 stops in 10 minutes). Everything that needs administrator rights (stop/start MySQL, move/initialise the data folder, stop/start the writer tasks, `sc failure`, durability) is asked of the helper: a pinned PowerShell script with 11 allowlisted actions over request/response files. SYSTEM never runs PHP (privilege split, 11 Dec).
- **Detect:**
  - the service will not start;
  - the error log shows corruption (`MY-011971`, `MY-013183`, …);
  - `CHECK TABLE` on the busy tables fails;
  - the write probe fails.
- **Repair, in order:**
  1. Mark `healing` in `authority.json`, so the heartbeat reports it.
  2. Stop the writers.
  3. **Move the data folder aside**: keep the newest 2 broken folders and delete older ones automatically.
  4. Initialise a fresh MySQL data folder with the same `my.ini`. The Edge DB user password comes from `appliance.env`; a new root password is generated and stored next to it, readable by SYSTEM only.
  5. Run `edge:local:db-init`.
  6. Put back the appliance's own data from the journal (W4): binding and lease state, PINs, unsynced outbox events.
  7. **Internet up:** `bootstrap-pull` plus normal ticks re-pull menu, users, stock, returns and the mirror.
  8. **Internet down:** load the last good Cloud snapshot kept on disk (new: the bootstrap/config snapshot file is retained), then the last local backup, then the journal.
  9. Run `edge:local:health`. Mark `healthy` and start the other tasks.
- **Lighter variant:** when MySQL itself is healthy and only the Edge schema is damaged, drop and recreate the schema instead of the whole data folder.
- **Service recovery:** add `sc failure` so Windows restarts `BingooEdgeMySQL` after a crash.

### W4. Its own data survives anything (appliance) — fixes C4 / P5

- **An append-only journal** at `<DataRoot>\journal\`. It is outside MySQL, encrypted with the existing recovery key, and flushed to disk on every write.
- **Every outbox envelope goes into it in the same step as the DB write.** The envelope is already full canonical JSON, so it alone can rebuild a sale.
- **It also records:** PIN credential changes, local customers, and authority state changes.
- **Compaction:** entries the Cloud has acknowledged are dropped from the journal.
- **Restore merges, never deletes:** backup first, then journal entries newer than the backup.

### W5. Switch to Offline that always completes (appliance) — fixes C6 / P4

| Check today | New behaviour |
|---|---|
| `LOCAL_DB_HEALTHY` | The switch waits for self-heal (W3) and then continues by itself. The screen says "Branch Server theek ho raha hai…". |
| `CONFIG_COMPATIBLE`, `SCHEMA_COMPATIBLE`, `BRANCH_BINDING_VALID` | Self-heal guarantees these (journal binding + kept snapshot). If still false, heal runs first. |
| `LOCAL_USERS_READY` | PINs come back from the journal, so they are never empty after a heal. |
| `STOCK_AUTHORITY_READY` | Auto re-pull when online. When offline, the kept snapshot provides the baseline. |
| `ENTITLEMENT_VALID` | The last ack survives in `authority.json`, so it is not lost when the DB is rebuilt. |
| `STANDBY_FRESH_ENOUGH` | **Warn, do not block.** Today a supervisor reason overrides it. New: the switch proceeds and shows "data X minute purana hai". |
| `AUTHORITY_TAKEOVER_SAFE` | **The one safety rule that stays.** With internet: a *cooperative* switch. The appliance asks the Cloud, and sells locally only after the Cloud acks `holder=edge`; the Cloud then refuses sales, so the switch is instant and safe. With no internet: a countdown to last ack + 150 s, then it switches by itself. |

- **Auto takeover stays OFF** (standing owner rule). A person presses once, and the system finishes the job.

### W6. Power and durability

- **Package:** the updater or wizard enforces these `my.ini` lines and restarts MySQL once, attended:
  - `innodb_flush_log_at_trx_commit=1`
  - `innodb_doublewrite=ON`
  - `innodb_flush_method=unbuffered`
  - `skip-log-bin` (kept)
- **Windows (wizard, elevated):**
  - Fast Startup off;
  - disk write-cache buffer flushing left on (Windows default);
  - power plan "never sleep".
- **Owner, once:**
  - a **UPS** for the PC, router and switch;
  - in the BIOS, **"Restore on AC Power Loss = Power On"** (the name varies by board).

### W7. Cloud: status line, Detach / Re-attach (email parked)

- **Migration** on `edge_branch_authority_leases`:
  - health: `edge_health`, `edge_health_reason`, `edge_health_at`;
  - detach: `detached_at`, `detached_by_user_id`, `detach_reason`.
- **Heartbeat:** stores the `health` block. The response adds `detached`.
- **`blocksCloud`:** returns false while detached. **Unlike today's release, a later heartbeat does not undo it.**
- **The 0.9.1 appliance obeys `detached`.** It refuses takeover and shows "Online-only (detached)".
- **Settings → Offline Edge**, both Owner-only (new permission `tenant.offline-edge.detach`, granted to Owner):
  - **Status line:** Theek / Bimaar (reason) / Theek ho raha hai / Chup since HH:MM / Detached by X.
  - **Detach / Re-attach** button: POST, CSRF, confirm, audit log.
  - Re-attach warns if the last heartbeat is older than 2 minutes.
- **Email alert:** parked until SMTP works. The design is a Cloud command every minute. It alerts on silence only while a shift is open or after a refused sale, so the nightly PC switch-off sends nothing.

## 4. Repairing Khatri: done by the 0.9.1 installer (owner at the PC, after closing)

The owner chose one install over a separate manual repair. The steps below are what the installer's repair step does by itself. Each one is rehearsed on the LAB with a deliberately corrupted `sales_orders` before the Khatri install.

1. **Cloud read-only:**
   - Khatri shifts closed and no held bills;
   - lease `released_at` set;
   - outbox pending = 0 on the Cloud side.
2. **PC:**
   - stop the `BingooEdge*` tasks (never `BingooPrintAgent`);
   - read the real `my.ini` durability lines;
   - read the first crash in `mysql-error.log`;
   - search the System log for Kernel-Power 41 / 6008.
3. **PC:**
   - start MySQL with no writers;
   - prove there are 0 unacknowledged outbox rows and 0 non-mirror sales;
   - export `edge_local_user_credentials` (the PINs) to a file.
4. **PC:**
   - stop MySQL and rename `mysql-data` to `mysql-data-broken-20261210`;
   - initialise a fresh data folder (same users and passwords from `appliance.env`, never printed);
   - start it, run `db-init` and `bootstrap-pull`.
5. **PINs:** put the PINs back and test one PIN login. If the activation epoch does not match, re-enrol through the wizard's user step instead (5 min).
6. **Re-enable and verify:**
   - enable `BingooEdgeAuthorityWorker`;
   - heartbeats every ~30 s in the Cloud nginx log;
   - `released_at` cleared;
   - `edge:local:health` = STANDBY_READY;
   - a `returnable/refresh` insert succeeds;
   - Khatri `/pos` stays 200 for 10 minutes.
7. **Stop rules:**
   - any unacknowledged outbox row;
   - any non-mirror sale;
   - fresh MySQL init fails.
   On any of these, revert by renaming the folder back, release the lease again, and keep the worker disabled. The Cloud keeps selling.

## 5. Impact (system map, `docs/system-map/system-map.json`, prod build 8 Dec)

| Area | Item | Change |
|---|---|---|
| Tenant table | `edge_branch_authority_leases` | +6 columns (health, detach). Writers: heartbeat, Detach/Re-attach. Readers: `blocksCloud` (every guarded POS/held/shift/table/return/split route) and the Offline Edge page |
| Master table | `edge_devices` | None |
| Tenant table | `branches` | None |
| Routes | tenant | +2 POST in `tenant.offline-edge` (detach, re-attach) and permission `tenant.offline-edge.detach` (Owner) |
| Routes | edge API | Heartbeat gains an optional `health` block; `returnable/refresh` gains optional `since`. Both backward compatible |
| Screen | Settings → Offline Edge | Status line + 2 buttons in the existing branches table. No new screen |
| Appliance | local DB | New probe table; `edge_local_meta` unchanged (state also mirrored to `authority.json`) |
| Appliance | files | `state\authority.json`, `journal\`, kept bootstrap snapshot, `mysql-data-broken-*` (max 2) |
| Appliance | tasks | + `BingooEdgeHeartbeat` (LOCAL SERVICE), + `BingooEdgeSelfHeal` (LOCAL SERVICE, startup + every 2 min), + `BingooEdgeSelfHealHelper` (SYSTEM, the only one; PowerShell, no PHP); `sc failure` on `BingooEdgeMySQL` |
| Tests | Cloud | Lease and heartbeat tests (health block, detached), Offline Edge page tests (status line, buttons, Owner-only), returnable `since` |
| Tests | appliance | Heartbeat loop with MySQL stopped, self-heal (corrupt table, missing data folder, no internet), journal replay (P5), the 9 checks (P4), cooperative switch, countdown switch |

## 6. Order of work and rollout

1. **Now:** no Khatri action. It sells on the Cloud, and the worker stays disabled.
2. **Cloud change (W7 + `since` in W2):**
   - backward compatible, Owner-only buttons;
   - MySQL suite for the touched classes;
   - attended closed-window deploy with a rollback branch.
3. **Appliance 0.9.1 (W1–W6):**
   - **LAB drills:**
     - hard power-off during trading (VM reset);
     - a deliberately corrupted `sales_orders`;
     - data folder deleted with no internet;
     - Switch to Offline with internet (instant) and without (countdown);
     - 1,000 offline sales, then a MySQL wipe, then a journal replay with every sale arriving at the Cloud once.
   - Then **one attended install** at Khatri, owner at the PC after closing. That install repairs the database (§4) and installs everything. The new tasks and `my.ini` need administrator rights (UAC), which the auto-updater does not have.

## 7. Open for the owner

- Which night he can be at the PC for the 0.9.1 install, once the LAB drills pass.
- UPS purchase, and the BIOS power-on setting at Khatri.
- The SMTP fix for `info@bingoopos.com`, when he wants the email alert back.

## 8. Contracts between the build streams (binding; change only through the lead)

### K1. Heartbeat `health` block and the `detached` answer (S1 Cloud, S2 appliance)

- **Request:** the appliance may add an optional block, `health: {db, can_take_over, reason, since, heal}`.
  - `db` is `ok`, `down`, `corrupt` or `healing`.
  - `can_take_over` is a bool.
  - `reason` is a string of at most 190 characters, or null.
  - `since` is ISO-8601, or null.
  - `heal` is `{phase, last_result, last_heal_at}`, or null.
  - It sits beside `seq`, `edge_state` and `build`. An invalid block is dropped and never refuses the beat (same rule as `build`).
- **Cloud storage, on the lease row:**
  - `edge_health` is `ok`, `sick` or `healing` (`down` and `corrupt` both map to `sick`).
  - `edge_health_reason` and `edge_health_at` are also set.
  - A beat with no `health` block leaves the three columns as they are, so a 0.9.0 appliance stays `null` ("unknown").
- **Cloud answer:** adds `detached` (bool), `detached_at` and `detach_reason`. A 0.9.0 appliance ignores them.
- **A sick appliance always sends `edge_state=standby`** (or `local_active` if it truly holds authority). It never claims a takeover while `can_take_over=false`.

### K2. Detach / Re-attach (S1)

- **Detach** (Owner only, route `tenant.offline-edge.detach`, POST, CSRF, confirm):
  - sets `detached_at`, `detached_by_user_id` and `detach_reason`;
  - runs the same `release()` as the command;
  - `blocksCloud()` returns **false first** while detached.
- **Holder = edge** (the appliance is selling offline):
  - Detach needs a second, typed confirmation.
  - The screen says its unsynced offline sales will still reach the Cloud.
  - Sale/return/finance ingestion must keep accepting that device's outbox while detached.
- **Heartbeats while detached:**
  - They are accepted (seq, health and `last_heartbeat_at` are stored) but never fence.
  - `edge_state=local_active` from a detached device gets 409 `EDGE_DETACHED`. The Cloud never hands authority to a detached Branch Server.
- **Re-attach** (Owner only, route `tenant.offline-edge.reattach`):
  - clears the three columns, and the next beat re-arms the fence as today;
  - warns, without refusing, when the last beat is older than 120 s.
- **Audit:** a `Log::info('[edge-setup-audit] …')` line, like auto-takeover.

### K3. `state/authority.json` (shared; class `App\Services\Edge\EdgeAuthorityStateFile`, already in the base branch)

- Keys are in `EdgeAuthorityStateFile::DEFAULTS`. Writes are atomic under `authority.lock`.
- `edge_local_meta` stays authoritative while the DB is healthy. Every writer of authority state also writes the file:
  - heartbeat ack: `seq`, `last_ack_at`, `lease_ttl_seconds`, `holder_seen`, `detached`;
  - takeover: the file is written **before** the DB commit;
  - handback;
  - bind/bootstrap: `device_id`, `tenant`, `branch_id`, `activation_epoch`;
  - self-heal: the `heal` block.
- **seq:** each beat uses `max(file.seq, meta.seq) + 1`. On STALE_HEARTBEAT the Cloud's seq is adopted into both.
- **Lapse check:** `cloudLeaseLapsedLocally()` uses the later of `file.last_ack_at` and `meta.authority_last_ack_at`.

### K4. `returnable/refresh?since` (S1, both sides)

- **Request:** body `{since: <cursor>}` is optional. Without it, the Cloud returns today's full package unchanged (0.9.0 appliances).
- **Response:** adds `mode` (`full` | `delta`) and `cursor`.
  - A delta carries only population sales that changed after the cursor (sale, its lines, payments and returns, same shape).
  - It also carries the data the appliance needs to prune sales that left the population.
- **Appliance:**
  - Stores the cursor in `edge_local_meta`. A missing or unknown cursor means a full pull.
  - **Never rewrites an unchanged row.**
  - Prunes `cloud_mirror` sales, and their children, that left the population, **except** sales referenced by a local return or a local outbox event.

### K5. Self-heal (S3)

- **Command:** `edge:local:self-heal [--if-needed] [--check-only] [--force] [--json]`.
- **Task `BingooEdgeSelfHeal`:** runs as LOCAL SERVICE at startup and every 2 minutes with `--if-needed`. When nothing is wrong it exits fast.
- **It starts a heal when** any of these is true:
  - the request file `state/heal.request` exists (written by the heartbeat loop on a crash loop or a failed write probe);
  - the service will not start;
  - corruption markers are in `mysql-error.log` since the last heal;
  - `--force`.
- **Phases** are written to `authority.json` `heal`: `detecting`, `stopping`, `moving_aside`, `initialising`, `schema`, `restoring_own_data`, `pulling_cloud` / `loading_snapshot`, `verifying`, `done` / `failed`.
- **No DB at all:** the heartbeat loop reports `health.db=healing` while the phase is not done or failed.
- **The heal never deletes** an outbox event, a PIN credential, or a local customer that is not provably in the journal or the backup. Otherwise it stops with `failed` and keeps the broken folder.

### K6. Journal (S3)

- **Location:** `<data_root>/journal/`, append-only NDJSON. Each line is encrypted with the recovery key, using the same envelope crypto as `EdgeBackupService`.
- **Appended after commit:** every outbox insert, every outbox state change to acknowledged (for compaction), every PIN credential write, and every local customer write. Each append is flushed and fsynced.
- **Compaction:** once a day or past 5 MB. Rewrite keeping only entries whose outbox is not acknowledged, plus the latest credential and customer entries.
- **Replay:** after a backup restore, re-insert anything newer than the backup, matched by `event_uuid`, `sale_uuid` and the credential id. Cloud ingestion is idempotent, so a replayed sale lands once.

### K7. Tasks, settings, install (S3)

- **`EdgeSupervisionPlan` + `Register-EdgeServices.ps1`:**
  - add `BingooEdgeHeartbeat` (`edge:local:heartbeat-loop`, continuous, LOCAL SERVICE);
  - add `BingooEdgeSelfHeal` (K5, LOCAL SERVICE) and `BingooEdgeSelfHealHelper` (SYSTEM, PowerShell only);
  - run `sc failure BingooEdgeMySQL` with restart actions.
- **Wizard update mode:**
  - rewrites the durability lines in `my.ini`, then restarts MySQL once;
  - runs `edge:local:self-heal --force-check` **before** the schema upgrade, so a broken DB is rebuilt during the install (§4);
  - turns Fast Startup off.
- **Updater:** stays LOCAL SERVICE and cannot do these, so 0.9.1 needs one attended install.

### K8. Switch to Offline (S2)

- **The local endpoint** records the request in `authority.json` `takeover` and answers at once: "switching". The page polls the status and shows the countdown or "theek ho raha hai".
- **The worker completes the switch:**
  - **Cooperative** (an acknowledged beat less than 60 s old): one direct beat with `edge_state=local_active`.
    - When the ack says `holder=edge`: pull the live-state mirror once more (the Cloud now refuses sales, so this copy is complete), then commit `local_active`.
    - If the appliance restarts and sees `holder=edge` while it is still standby: it finishes the pending takeover. With no pending request, it hands back through the handback endpoint.
  - **Countdown:** at `last_ack + TTL + skew`.
  - **DB unhealthy:** wait for the heal (K5), then continue.
- **Readiness checks:** see W5. Only the safe-moment rule (`AUTHORITY_TAKEOVER_SAFE`, or the cooperative ack) can hold a switch back. A missing PIN, binding or entitlement is restored first; if it cannot be, the page names the one thing to do.
- **Auto takeover stays OFF.**

### Streams and file ownership

| Stream | Worktree / branch | Owns |
|---|---|---|
| S1 Cloud | `pos-saas-e10-s1` / `e10/s1-cloud` | lease migration + `EdgeAuthorityLeaseService` + `EdgeAuthorityApiController` (K1, K2); Offline Edge controller/view/routes/permissions; returnable projection and controller + appliance `EdgeReturnableCacheClient` / `EdgeReturnableSaleCacheService` (K4) |
| S2 Heartbeat + switch | `pos-saas-e10-s2` / `e10/s2-heartbeat` | `edge:local:heartbeat-loop`, `EdgeAuthorityService`, `EdgeAuthorityLeaseClient`, `EdgeAuthorityTick`, `EdgeStandbyFreshnessService` (timeouts / time budget only), the worker command, `EdgeLocalAuthorityControlController` + the switch page (K1 sender, K3 writers, K8) |
| S3 Self-heal + journal + install | `pos-saas-e10-s3` / `e10/s3-selfheal` | `edge:local:self-heal`, journal, backup/restore merge, kept snapshot, outbox/credential/customer journal hooks, `EdgeSupervisionPlan`, `scripts/edge/*` (wizard, register, update), `my.ini` (K5–K7) |

- `config/edge.php` already lists both new commands in `cli_allowlist`.
- **Test DB sets:**
  - S1: `pos_test_master_e10s1` / `pos_test_tenant_e10s1_edge` / `pos_test_edge_local_e10s1`;
  - S2 and S3: the same pattern with `e10s2` and `e10s3`.
- Targeted classes only, one run at a time per stream. The full MySQL gate is run by the lead after integration.

### K9. Own-data recovery (S4 provides, S3 calls), added at stream start

- **Owner:** S4. The class is `App\Services\Edge\SelfHeal\EdgeOwnDataRecovery`. If S3 defines `App\Services\Edge\SelfHeal\EdgeOwnDataRecoveryContract`, S4's class implements it.
- **`captureFromLiveDb()`:** reads the old DB table by table while it is still readable.
  - It exports the appliance-only data to an encrypted file under `<data_root>/heal/`: unsynced outbox, PINs, local customers, meta binding and authority, and open local orders and shifts.
  - A corrupt table is reported, never fatal.
- **`restoreInto(?file)`:** works on a fresh, bootstrapped schema.
  - Source: the captured file, else the newest decryptable backup. The journal replay comes after either.
  - It merges and never deletes, and it maps PIN credentials to the new activation epoch.
- **`unsyncedEventCount()`:** comes from the DB, or else from the journal. It is null when unknown.
- **Fourth stream:** S4 Journal + own-data recovery, worktree `pos-saas-e10-s4` / branch `e10/s4-journal`, DB set `e10s4`. S4 owns:
  - K6, K9;
  - backup coverage and merge-restore;
  - the outbox, credential and customer journal hooks.

### W8. Email alert, back in scope (10 Dec ~19:00 PKT)

- The POS session tested the production login for `info@bingoopos.com` and it works; the 535 failure no longer happens. The alert uses that platform mailer.
- **Owner:** S1. The design replaces the "parked" note in W7.
- **Command:** `edge:alerts:watch`, every minute, inside the Cloud-only scheduler guard.
- **Episodes:** each sends one email.
  - **Silent:** more than 120 s with no heartbeat, **and** either a shift is open or a sale was refused during the silence. The nightly switch-off stays quiet.
  - **Sick:** for more than 60 s.
  - **Back to normal:** after an alerted episode.
- **Sending:** inline, not queued. A failed send retries the next minute.
- **Recipients:** the platform list `EDGE_ALERT_EMAILS`, plus an Owner-only "Alert email" field on Settings → Offline Edge.
