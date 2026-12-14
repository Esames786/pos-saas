# WEB-PRAYER-BREAK-1 — namaz break on the ordering website (14 Dec 2026)

## Ask (owner, 14 Dec)
"Add feature for namaz break in website, switch on for Kashif Food: namaz break 1–2, website temporarily
won't take orders for Jumma namaz." Then: "add setting". Same message: Kashif Food website Sunday orders
start from 4 PM.

## What exists
- Website Settings → Opening hours: ONE window per day (`web_settings.hours[day] = {open, close, closed}`),
  read by `WebsiteAvailability::status()` (page + checkout), `WebsiteSeo::restaurantLd()` (Google hours)
  and the order page's status pill (`D.hours`). No way to stop orders in the middle of a day.

## Decision
- No new screen, no new switch: two more boxes per day in the same Opening hours table,
  "Namaz break from" / "Break to". Both empty = no break (default for every tenant).
- Saved inside the same `hours` JSON only when set (`break_from`, `break_to`) — a day without a break keeps
  exactly the shape it has today. No migration.
- Rules: start and end both, start before end, same day; a day marked closed drops its break.
- During the break the website shows "We are on a prayer break. We take orders again at 2:00 PM." and
  checkout refuses with the same words. The tenant's own "Message when closed" is NOT used for the break
  (Kashif Food's had "We open at 11:30 AM" typed in — wrong during a break).
- Order page pill: "Open · prayer break in 25 min" in the last hour before; "Prayer break · orders again
  2:00 PM" during it.
- Google (JSON-LD): a day with a break inside its hours is sent as two parts (open → break, break → close).
- Settings screen: the "Message when closed" box now says to leave it empty so the website shows each day's
  right opening time.

## Impact (system map)
- Tables: `web_settings` (`hours` JSON gains two optional keys; no schema change).
- Screens: Website Settings (`tenant.online-ordering.settings.edit/update`), customer order page `/order`
  and checkout `/order/checkout`. No new route, no permission change.
- Code: `WebsiteAvailability`, `WebsiteSettingsController`, `WebsiteSeo`, `tenant/online-ordering/settings`,
  `website/order` blades.
- Tests: `OnlineOrderingSetupMySqlTest` (save/show/validate), `OnlineOrderingStorefrontMySqlTest` (page
  status, message, pill data, JSON-LD), `OnlineOrderingCheckoutMySqlTest` (real checkout refused in the
  break, accepted before/after and on other days). Sabotage (break check removed) turns the page and
  checkout tests red.
- POS, Edge appliance, money, stock, GL: untouched.

## Data changes on Kashif Food (prod)
- 14 Dec (done, owner's word): Sunday opens 16:00 (was 11:30), closes 00:30 as before; the typed
  closed message "Sorry, we are closed right now. We open at 11:30 AM." cleared so the website says the
  right time per day ("We are closed right now. We open at 4:00 PM." on Sunday morning).
- After deploy: Friday break 13:00 → 14:00.

## Deployment record (14 Dec 2026, ~14:30 PKT)
- Owner's word: "kardo deploy". Merge `617d6bad` (branch `0589d6ab` + map `ebd031a5`), pushed, origin == HEAD.
- `deploy.sh` exit 0, tenants ok=13, nothing to migrate (no schema change). No maintenance mode; PHP-FPM reload.
- Permissions: no role lost anything, no user lost a role. Smoke 13/13: tb_diff=0, neg_on_disallowed=0,
  department_negative=0. Log errors today 16 → 16 (old KK `jobs` table error and an early-morning
  financedemo session error, both before the deploy).
- Kashif Food data after deploy: Friday `break_from` 13:00, `break_to` 14:00 (open/close 11:30–00:30 kept).
  Checked: Fri 12:59 takes orders; 13:00, 13:30, 13:59 "We are on a prayer break. We take orders again at
  2:00 PM."; 14:00 takes orders; Thu 13:30 takes orders; Sun 13:30 "We are closed right now. We open at 4:00 PM."
- Live https://kashiffood.com/ (new code): page data carries Friday's break and Sunday 16:00; Google hours
  Friday 11:30–13:00 + 14:00–00:30, Sunday 16:00–00:30.
- First real Jumma: 18 Dec 2026 — check the page at 13:00–14:00.
