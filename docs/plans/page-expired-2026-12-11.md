# PAGE-EXPIRED-1: a stale security token is never a dead end (11 Dec 2026)

**Owner, 11 Dec:** "agar ziyada dair tak login screen open rahe to login karain to login to hojata hai lekin timeout ya
session ka error aata hai, link se dashboard open hojata hai" → "yes kardo" (login fix + website checkout retry).

## What prod shows (read-only, nginx access logs 10–11 Dec)

`POST /login` answered 133 times: 106 × 302 (signed in), **25 × 419 "Page Expired"**, 2 × 499.

| Kind of 419 | Count | What happened |
|---|---|---|
| Second press | 17 | The first press signed in (302); 0–11 s later the same browser sent the form again with the token from before sign-in. The user IS signed in, sees "Page Expired", opens the link and the dashboard works. |
| Page open > 2 h | 1 | The session (120 min) ended while the login page stayed open. |
| Other repeats | 7 | More presses from the same address 1–30 min later. |

Website: `POST /order/checkout` answered 419 only once in 15 days (5 tries by one customer on 11 Dec, 13 min after
opening the page from Google, no order). The page showed "CSRF token mismatch." and every retry sent the same old token.

## The change

1. **Login page** (`resources/views/auth/login.blade.php`, tenant + Master share it): after the first press the button
   turns into "Signing in…" and further presses / Enter are ignored. Going Back to the page enables it again.
2. **419 on the login form** (`App\Support\PageExpired`, registered in `bootstrap/app.php` `withExceptions`):
   - already signed in (the second-press case) → open `/dashboard`;
   - not signed in (page open too long) → back to `/login` with "This page was open for a long time, so it expired.
     Please sign in again." and the email kept.
3. **419 on website checkout**: the answer carries the session's current token; the order page puts it in place and
   sends the SAME order once more (its order key already makes a repeat one order). A second 419 tells the customer to
   refresh the page (the cart is kept in the browser).
4. Every other 419 is unchanged (Laravel's normal page / JSON).

No new screen, route, table, permission or Master switch; all tenants and Master at once (a fix, not a feature).

## Impact (system map)

- **Routes:** `tenant.login.post`, `central.login.post`, `website.order.checkout` (POS subdomain `/order`) and
  `website.domain.checkout` (the restaurant's own domain) — only their 419 answer.
  _First deploy (`4d18eb94`) covered only `website.order.checkout`; the live check on the restaurant's own domain still
  answered "CSRF token mismatch." → follow-up adds `website.domain.checkout` + a test on an own-domain host._
  Pages: `tenant.login` / `central.login` (button), `website.order` + website-domain home (order page script).
- **Tables:** none written by the change. `sessions` is read as before.
- **Tests:** new `tests/MySql/PageExpiredMySqlTest.php` (CSRF check really ON: Laravel skips it in tests, so the test
  binds a subclass that does not); existing `TenantLoginCsrfContextMySqlTest`, `OnlineOrderingCheckoutMySqlTest`,
  `OnlineOrderingStorefrontMySqlTest`, `Unit/Tenant/TenantMiddlewarePriorityRegressionTest`.

## After deploy

Watch `POST /login` 419s in the nginx log for a few days: the second-press kind should become 302 → `/dashboard`.

## Deployment record (11 Dec 2026)

- **`4d18eb94`** deployed 18:19 UTC (23:19 PKT): roles snapshot before/after "no role lost anything", smoke 13 × clean,
  "Nothing to migrate". Live: demo login page carries the one-press guard; a stale-token login comes back to the login
  page with the message and the email; the order page carries the retry. **But** the restaurant's own domain still
  answered "CSRF token mismatch." (route `website.domain.checkout` not handled).
- **`753c240b`** deployed 18:25 UTC (23:25 PKT) with that fix: snapshot OK, smoke 13 × clean, nothing to migrate. Live
  stale-token checkout (no retry sent, so no order) on kashifbeefkhatribiryani.pk, kashiffood.com and
  khatribiryani.bingoopos.com/order: all three answer 419 with the new message and a token.
- Nothing else touched: no data, switch or tenant setting changed.
