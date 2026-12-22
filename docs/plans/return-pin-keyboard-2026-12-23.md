# RETURN-PIN-KEYBOARD-1 — return screen PIN box opens the full keyboard on a phone (23 Dec 2026)

## Why

A shop's manager PIN now holds letters (set 19 Dec, changed again 23 Dec at the client's request). The same night the
client wrote that a sale return "does not post from the mobile". The server had **no** failed approval or return post from
that shop all day: the phone never sent one. The return screen's PIN box carried `inputmode="numeric"`, so a phone showed
only a number pad and the letters of the PIN could not be typed. On a PC keyboard `inputmode` does nothing, which is why the
two returns that night were posted from a counter PC without trouble.

The POS's own manager prompt (cancel, discount, held order) never had `inputmode`; `CancellationPolicyRegressionTest`
already keeps the old numeric box out of it. Only the two return prompts still had it.

## Change

| File | Before | After |
|---|---|---|
| `resources/views/tenant/sales-returns/create.blade.php` (`RETURN_PIN_FIELD`, return with a bill) | `inputmode="numeric" autocomplete="off"` | `autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"` |
| `resources/views/tenant/sales-returns/partials/no-bill.blade.php` (`#nb-pin`, return without a bill) | `type="password" inputmode="numeric" autocomplete="off"` | `type="password" autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"` |

`autocapitalize="off"`: PINs are case-sensitive; a phone must not turn the first letter into a capital.
The Edge (Branch Server) prompt is unchanged: there `managerCredentialFieldsHtml()` draws employee code + credential and
ignores the page's attributes.

No migration, no route, no permission, no switch.

## Impact (system map)

- Tables: none.
- Screens: Sales Return › create (with a bill; without a bill where `return_no_bill` is on).
- Tests: `SalesReturnManagerApprovalMySqlTest::test_both_return_pin_boxes_open_a_full_keyboard_on_a_phone` (new, renders
  both pages through the controller); `SharedSecondaryScreensTest` (expected attribute string updated).

## Proof

- New HTTP test renders `/sales-returns/create?sales_order_id=…` (branch `manager_required`) and
  `/sales-returns/create?mode=no_bill`, and asserts both PIN boxes carry no `inputmode` and do carry `autocapitalize="off"`.
- The guard bites: with the old `create.blade.php` the test fails on `RETURN_PIN_FIELD`; with the old `no-bill.blade.php`
  it fails on `#nb-pin`.
- Green: SalesReturnManagerApprovalMySqlTest 12/12, SalesReturnCreateUxMySqlTest 4/4, SalesReturnPostedOnceMySqlTest 12/12,
  MedicalCounterMySqlTest 11/11, EdgeCashierReturnParityHttpMySqlTest 4/4, EdgeCashierReturnHttpMySqlTest 4/4,
  EdgeSharedPosViewMySqlTest 8/8, EdgeSharedPosRegressionGateMySqlTest 7/7, SharedSecondaryScreensTest 5/5,
  CancellationPolicyRegressionTest 2/2.

## Deployment record (23 Dec 2026, ~00:51 PKT)

- Merge `044861f4` (fix `d3b1b3b8`, system map `b4a2072e`) pushed; origin == HEAD before deploy.
- `bash deploy.sh`: exit 0, nothing to migrate, tenants ok=13 skipped=0, caches rebuilt, PHP-FPM reloaded.
- Permissions before/after: no role lost anything, no user lost a role.
- Smoke 13/13: tb_diff=0, neg_on_disallowed=0, department_negative=0 (before and after).
- Log errors today: 28 → 28.
- Live compiled view of the return screen: `attrs: 'autocomplete="off" autocapitalize="off" autocorrect="off" spellcheck="false"'`.
- Next real proof: the first return approved from a phone at the shop that asked (its branch needs a manager for returns).
