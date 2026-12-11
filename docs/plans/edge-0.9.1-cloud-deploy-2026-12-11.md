# Edge 0.9.1 — Cloud deploy runbook (prepared 11 Dec 2026, NOT authorized)

The Cloud half of the Branch Server self-heal (plan `edge-branch-server-self-heal-2026-12-10.md`, W2 `since`, W7, W8). It ships
before the appliance 0.9.1 install and is safe with today's 0.9.0 appliances. **Needs the owner's GO and "push karo"; attended,
closed window only (after the pilot shop closes, before it opens). Never during trading.**

## What reaches production

Branch `feat/edge-self-heal-20261210` = production `87a82479` (merged in `c8e62e21`, 11 Dec evening) + the 0.9.1 work + the 0.9.2 fixes `9610925b` (returns-copy names on the appliance class, periodic-task triggers, heartbeat-first update order). No other unreleased commits.

**State on 11 Dec evening:** the pilot Branch Server already runs **0.9.1** (attended install 16:48 PKT), heartbeating every 20 s, lease live (not released). Its returns copy fails to save (fixed in 0.9.2), so it still pulls the full ~12 MB package every ~20 s; the Cloud delta only takes effect once 0.9.2 is installed there.

| Kind | Change | Effect on today's shops |
|---|---|---|
| Tenant migrations (additive) | `2026_12_10_000001` lease `edge_health`/health time/detach columns; `2026_12_10_000002` lease `alert_state`/`alert_sent_at`/`alert_episode_started_at` + `branches.edge_alert_emails` | ALTER ADD COLUMN only, nullable. No data rewritten. |
| Heartbeat API | accepts a `health` block; answers 409 `EDGE_DETACHED` to a detached device | A 0.9.0 beat (no health block) is handled exactly as before. |
| Returnable refresh | `?since=` delta with a signed cursor, full every 6 h | A 0.9.0 appliance never sends `since`: full package as before. |
| Settings → Offline Edge | status line; Owner-only **Detach / Re-attach** and **Alert email** field | Owner only (deploy.sh grants Owner all tenant permissions; no other role gets them). No new screen. |
| Scheduler | `edge:alerts:watch` every minute, without overlapping | Only branches with a heard-from, not detached lease. Silent >120 s with a shift open or a refused sale, or sick >60 s → one email per episode + one "back to normal". A lease a person released after its last beat is quiet. No recipients → nothing sent. |
| Error handler | `bootstrap/app.php` repair notice | Returns at once unless the app role is Branch Server and the path is `/edge/local*`: no Cloud effect. |
| Appliance-only code | self-heal, journal, heartbeat loop, wizard, scripts | Inert on the Cloud (Branch Server role / CLI allowlist only). |

## Before (read-only)

1. Pilot shop closed: no sale in the last 30 minutes; nobody at the counters.
2. `git -C D:/laragon2/www/pos-saas-e10-heal log --oneline -1` = the reviewed commit; base contains production (`git rev-list --count HEAD..origin/feat/14d-2-plan-upgrade-requests` = 0).
3. On the server: `git -C /var/www/html/pos-saas rev-parse HEAD` = `87a82479…`; `git status --short` empty (untracked `public/edge-dl/` is the private 0.9.1 download — delete it once the 0.9.2 one replaces it).
4. Recipients: if the owner has given the IT email, add `EDGE_ALERT_EMAILS=<address>` to the server `.env` **before** `deploy.sh`, so `config:cache` includes it. Never in the repo.

## Deploy

1. In the production checkout `D:/laragon2/www/pos-saas` (branch `feat/14d-2-plan-upgrade-requests`): `git merge --no-ff feat/edge-self-heal-20261210 -m "Merge E10-HEAL: Branch Server self-heal, Cloud side (health heartbeat, Detach/Re-attach, status line, email alert, returnable delta)"`.
2. Tag the old head: `git tag pre-e10-heal-87a82479 87a82479`. Push the branch and the tag (only on "push karo"). Check origin == HEAD.
3. `ssh -i /c/Users/Dell/.ssh/bingoo_prod root@187.77.140.39`, then `cd /var/www/html/pos-saas && bash deploy.sh`.

## Smoke (stop on anything unexpected)

- deploy.sh finished; the standard numbers: `tb_diff=0`, `neg_on_disallowed=0`, `department_negative=0`.
- Every tenant migrated: `edge_branch_authority_leases.alert_state` and `branches.edge_alert_emails` exist on each tenant DB.
- `sudo -u www-data php artisan schedule:list | grep edge:alerts:watch` shows the minute entry.
- `sudo -u www-data php artisan edge:alerts:watch --tenant=<pilot tenant code>` → `done: …` with no `_sent` line (the pilot beats every 20 s: healthy, quiet).
- Pilot shop: cashier `/pos` 200 and a Pay/Hold works; Owner `/settings/offline-edge` 200 with the status line; a cashier gets 403 on Detach.
- `storage/logs/laravel-<date>.log` (daily files): no new errors for 10 minutes; the pilot lease keeps `not_fenced` with age ≤ 40 s.

## Rollback

Code only: `git reset --hard pre-e10-heal-87a82479` on the server checkout, then `bash deploy.sh` (needs the owner's word). The new
columns stay; nothing reads them in the old code. The Online POS fence does not depend on any of them.

## After

- The pilot Branch Server then gets the attended **0.9.2** setup (same wizard as 0.9.1), after closing; then one PC restart (BIOS: power on after AC loss).
- Rebuild the system map on the production branch (already rebuilt on the feature branch, commit `b7805731`).
