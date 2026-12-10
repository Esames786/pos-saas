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

- **New elevated startup task `BingooEdgeSelfHeal` (SYSTEM).** It runs before the others start. The heartbeat loop also triggers it on a MySQL crash loop: 2 stops in 10 minutes.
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
| Appliance | tasks | + `BingooEdgeHeartbeat` (LOCAL SERVICE), + `BingooEdgeSelfHeal` (SYSTEM, startup); `sc failure` on `BingooEdgeMySQL` |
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
