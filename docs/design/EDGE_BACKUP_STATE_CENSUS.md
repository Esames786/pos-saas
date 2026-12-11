# Edge appliance recoverable-state census

What an encrypted backup MUST capture so a replacement Branch Server loses nothing that affects money,
stock, shift, dine-in/table, KOT, printing correctness, or exactly-once sync. Reviewed against the real
Branch-Server-owned schema (edge migrations + the shared tenant tables the offline POS writes).

Classification: **BACKED_UP** (captured), **CLOUD_REDERIVABLE** (comes back from the Cloud bootstrap/config
import on box B), **SAFE_EPHEMERAL** (loss is safe; deterministically rebuilt at runtime).

| Table | Class | Why |
|---|---|---|
| `edge_local_meta` | BACKED_UP | the appliance binding (tenant/branch/device/epoch/revision) |
| `edge_local_user_credentials` | BACKED_UP + JOURNAL | offline local auth (Argon2id, epoch-fenced) |
| `customers` (**`edge_origin='local'` rows only**) | BACKED_UP + JOURNAL | 0.9.1: customers added at the till while offline (`customer_uuid` identity, ids ≥ 1 000 000 000); Cloud-mirrored rows are CLOUD_REDERIVABLE and are neither captured nor deleted by a restore |
| `customer_addresses` (**`edge_origin='local'` rows only**) | BACKED_UP + JOURNAL | 0.9.1: addresses added at the till (`address_uuid` identity) |
| `manager_approvals` | BACKED_UP | 0.9.1: offline manager approvals — referenced by sales / lines / cancellations |
| `shifts` | BACKED_UP | **money** — open shift + cash reconciliation; `sales_orders.shift_id` depends on it |
| `cash_count_lines` | BACKED_UP | 0.9.1: **money** — the shift-close denomination count (`currency_denominations` is config) |
| `restaurant_table_sessions` | BACKED_UP | dine-in — active table sessions; held/paid sales reference them |
| `sales_orders` | BACKED_UP | local sales **including held/draft** (`status='held'`, `is_draft`) |
| `sales_order_lines` | BACKED_UP | sale lines (held lines included) |
| `sale_payments` | BACKED_UP | money |
| `kot_batches` / `kot_batch_lines` | BACKED_UP | KOT state — so a restore does not lose/duplicate kitchen tickets |
| `sales_order_line_cancellations` | BACKED_UP | 0.9.1: KOT item cancellations (manager approval + `void_reasons` config reference) |
| `print_jobs` | BACKED_UP | local print queue + printed history — a printed job must not reprint after restore |
| `edge_local_print_deliveries` | BACKED_UP | Edge print delivery state (per-printer FIFO / retry) |
| `edge_operational_stock_baselines` / `_balances` / `_movements` | BACKED_UP | **stock** — accepted selling authority + movement history |
| `edge_baseline_cutovers` | BACKED_UP | cutover audit / lineage |
| `edge_sync_outbox` | BACKED_UP + JOURNAL | **exactly-once** — pending / leased / acknowledged / failed_permanent un-synced sales, returns, supplier-finance and purchase-return events (every family goes through `EdgeSyncOutboxService` → `EdgeSyncOutbox::create`) |
| F1 returns / F2 supplier finance / F3 purchase returns (`sales_returns*`, `edge_returnable_sale*`, `edge_supplier_finance_*`, `edge_local_supplier_finance_*`, `edge_purchase_return_*`, `edge_local_purchase_return_*`) | BACKED_UP | local documents + projections; their Cloud-bound events are outbox rows (journaled) |
| config catalog: `products`, `product_variants`, `categories`, `payment_methods`, `branches`, `terminals`, `users`, `restaurant_tables`, `restaurant_floors`, `printers`, `category_printer_mappings`, units, prices, recipes, modifiers | CLOUD_REDERIVABLE | replicated from Cloud by bootstrap/config-refresh at stable Cloud ids; box B re-imports it BEFORE restore. Restore fails closed if a required reference is still absent. |
| official Cloud stock (`stock_balances`, `stock_ledgers`, `inventory_batches`), `journal_*`, `cash_bank_account_transactions` | NOT EDGE-OWNED | the Cloud is the authority; the appliance never hosts them |
| `edge_local_print_worker_state` | SAFE_EPHEMERAL | print-worker lease/heartbeat; a stale lease auto-expires and the worker re-establishes |
| `edge_auth_audit` | SAFE_EPHEMERAL | audit log only; no money/stock/exactly-once consequence |
| `edge_consumed_assertions` | SAFE_EPHEMERAL | enrollment one-time-assertion replay guard; a fresh re-pair issues a new assertion |
| `edge_local_backups` | SAFE_EPHEMERAL | the backup audit log itself (self-referential) |

## Restore ordering (fresh box B)
1. fresh Edge schema (migrations) → 2. Cloud bootstrap/config import (config catalog at stable ids) →
3. reference-integrity precheck (every config id the recoverable rows need must resolve) →
4. atomic restore of the BACKED_UP tables (parents-first) → 5. non-destructive schema upgrade if older.

A restore into a box whose config is not yet bootstrapped is REFUSED (`RESTORE_REFERENCE_UNRESOLVED`), never
forced by disabling FK checks.

## 0.9.1 self-heal additions (docs/plans/edge-branch-server-self-heal-2026-12-10.md, W4 / K6 / K9)

**Partial backups.** The snapshot reads table by table (`EdgeTolerantTableReader`, one REPEATABLE READ transaction). A
table the database cannot read (corrupt tablespace, missing file, a query that kills the connection) is skipped and named
in the manifest (`unreadable_tables`, `consistent`) and the audit row gets `status = partial`; every other table is still
backed up. A non-transient read failure writes the K5 request `<state dir>/heal.request` (state dir =
`EdgeAuthorityStateFile::directory()`; JSON `{v, requested_at, requested_by, reason, updates[]}`, non-secret). Pruning never
deletes the newest COMPLETE backup.

**JOURNAL (K6).** Rows marked `+ JOURNAL` are also appended, after each commit, to `<data_root>/journal/edge-journal.ndjson`
(dev: `storage/app/edge-journal`; config `edge.journal.dir`): one line per entry, each sealed with the backup recovery key
(same envelope as the backup: random DEK, AES-256-GCM, DEK wrapped by the recovery key), flushed + fsync'd. Entry types:
`outbox.insert` (full envelope + content hash), `outbox.ack` (Cloud-verified acknowledgement), `credential.upsert`,
`customer.upsert`, `customer_address.upsert`, `checkpoint`. Compaction (daily or past 5 MB; temp + fsync + rename) keeps the
un-acknowledged outbox inserts, the newest credential per user, the newest customer/address per uuid, and the last
checkpoint. The hourly backup re-seeds the journal from the DB when it was never seeded, is degraded (a failed append),
or has a torn line.

**Merge restore (K9, `EdgeRestoreService::merge`, `edge:local:restore --merge`, `EdgeOwnDataRecovery::restoreInto`).**
Never deletes. Own data (binding/authority, credentials, local customers + addresses, outbox) merges row by row by identity
(`sale_uuid` + `content_hash`, `user_id` + highest `credential_version`, `customer_uuid` / `address_uuid`); the operational
tables merge insert-if-absent only while the appliance holds authority (`local_active` / `handing_back`). Then the journal is
replayed with the same primitives. The old all-or-nothing `edge:local:restore {path}` stays for the replacement-box path but
now REFUSES (`RESTORE_WOULD_DROP_UNSYNCED`) when it would delete an un-synced event the backup does not contain.
