# Changelog

## 0.3.4 (2026-12-31)

- **The settings form says in plain words whether Midtrans is connected**, for tests or for real
  payments, what the Sandbox switch does, and when real payments still need their keys before it is
  switched off. The names of the keys and the notification address are in [docs/setup.md](docs/setup.md).
- The Midtrans line in Features says what customers can pay with, also in Indonesian.

## 0.3.3 (2026-12-24)

Update with `composer update sunrice/commerce-midtrans`. Nothing to set for a store whose server key
and signature key are still the same, and no change to a published config file.

- **Signature Secret Key**: since 28 October 2026 Midtrans signs notifications with its own key instead
  of the server key. Set `MIDTRANS_SIGNATURE_KEY` and `MIDTRANS_SANDBOX_SIGNATURE_KEY` before you use
  a new server key or regenerate the signature key; two with a comma between while one is replaced.
  Empty: the server key, as before. README: [Replacing a key](README.md#replacing-a-key).
- A notification with a missing or non-text part is refused with `400`; some gave a `500`.
- The health check "Midtrans payments" says whether notifications are checked with the signature key or
  the server key. A refused signature logs what to look at, at most once an hour per mode.
- A server key that has ended or may not expire transactions no longer keeps an unused payment page
  open: the page is still cancelled, and the log has a warning instead of an info line.
- README: the permissions a limited server key needs.

## 0.3.2 (2026-12-06)

- The **Sandbox (test mode)** switch shows on for a method that was never saved, as it runs; it
  showed off, so saving the form unchanged switched the method to live.

## 0.3.1 (2026-12-06)

- The settings form's status line ("Not configured: add … to .env") and the refund refusal read in
  Indonesian for staff whose panel language is Bahasa Indonesia (`resources/lang/id.json`).

## 0.3.0 (2026-12-06)

Needs Sunrice Commerce 0.6 (`sunrice/commerce` `^0.6`, Sunrice 0.8). Update with
`composer require sunrice/commerce-midtrans:^0.3 -W`. No migration. Store owners: see
[docs/setup.md](docs/setup.md) for keys, the notification URL and the go-live checklist.

- **Breaking**: no Midtrans SDK. `MidtransSdkClient` and the `midtrans/midtrans-php` dependency are
  gone; `MidtransHttpClient` (Laravel's HTTP client) is bound instead, with connect/total timeouts and
  retries on no answer or a 5xx. `MidtransClient` gains `expire()`, `refund()` and `cancelSnap()`.
- **Hosted checkout always**: `Midtrans` itself implements `StartsCheckoutSession`;
  `CheckoutSessionMidtrans` stays as a deprecated alias.
- **Mode check**: a notification for a payment made in the other mode (sandbox vs live) is refused,
  so a test payment can never pay a live order; status checks, refunds and cancels use the payment's
  own mode's key.
- **Amount and currency mismatches** are noted on the order's timeline and answered `200`
  (ignored) instead of `400`, so Midtrans stops resending them; they are never recorded as paid.
- **Refunds from the admin** through Midtrans' refund API (idempotent `refund_key`); bank transfers
  are refused with a clear message. Refund notifications for a refund the admin started aren't
  counted twice.
- **Closing pages**: when Commerce cancels or expires a Midtrans payment (cancelled order, another
  method chosen, deadline), a queued job expires the transaction at Midtrans (`SupportsCancel`).
- **Failover**: 3 failed Snap pages within 5 minutes take Midtrans off checkout for 5 minutes, so
  shoppers get the next method in the store's payment order (e.g. Xendit); configurable.
- **Health check** "Midtrans payments": Not configured / switched on without a key / sandbox in
  production / down. The settings form starts with the same status line.
- Notification data kept on the payment is a whitelist (no signature).
- Docs: [docs/setup.md](docs/setup.md); tests with `Http::fake()` and Midtrans' documented payloads.

## 0.2.0 (2026-11-21)

Works with Sunrice Commerce 0.4 (and Sunrice 0.8) as well as 0.1 to 0.3 (`sunrice/commerce`
`^0.1 || ^0.2 || ^0.3 || ^0.4`). Update with `composer update sunrice/commerce-midtrans`.

- Works with Sunrice Commerce 0.4: tested against it with Sunrice 0.8; no code changes for it.
- Added hosted checkout session support on compatible Commerce versions. Returning from Snap
  before payment starts restores checkout. A pending payment keeps the original order totals.

## 0.1.2 (2026-11-19)

Works with Sunrice Commerce 0.3 as well as 0.1 and 0.2. No code changes: commerce 0.3's deposits
work as they are, and the README covers the scheduler, deposits and troubleshooting.

- README: the scheduler as the webhook safety net, deposits, and troubleshooting with the webhook
  log.

Works with Sunrice Commerce 0.3 (`sunrice/commerce` `^0.1 || ^0.2 || ^0.3`). Its deposits need no
change here: the deposit and the balance are separate payments, each with its own Snap transaction
for its own amount. Tests cover a deposit order end to end (skipped on commerce 0.1 and 0.2).

## 0.1.1 (2026-11-07)

Works with Sunrice Commerce 0.2 (`sunrice/commerce` `^0.1 || ^0.2`) as well as 0.1. Nothing else changes.

## 0.1.0 (2026-11-06)

The first release, moved out of Sunrice Commerce. Needs Sunrice Commerce 0.1 (`sunrice/commerce`,
on `sunrice/admin` and `sunrice/cms` 0.6), PHP 8.4 and Laravel 13. Its settings page is Settings → Store → Payments → Midtrans, at
`/admin/commerce/settings/payments/midtrans`.

Renamed before the first release to match the other commerce packages (`sunrice/commerce-biteship`):
the package is `sunrice/commerce-midtrans` (was `sunrice/midtrans`), the namespace
`Sunrice\CommerceMidtrans\` (was `Sunrice\Midtrans\`), the config `config/commerce-midtrans.php` with
key `commerce-midtrans` and publish tag `commerce-midtrans-config` (were `midtrans` and
`midtrans-config`), and the repository
[sunrice-commerce-midtrans](https://github.com/Digital-Citra-Kreatif/sunrice-commerce-midtrans). The
module and method key stay `midtrans`, so the webhook URL and the `.env` keys are unchanged.

- The `midtrans` module (group Payments, needs `payments`, off by default) and the `midtrans`
  payment method: Midtrans Snap as a redirect, created once per payment and reused.
- Notifications verified with SHA-512 of `order_id`, `status_code`, `gross_amount` and the server
  key; settlement and accepted captures paid, pending and challenged captures pending, denials
  failed, expiry expired, refunds recorded by the refunded total.
- The status asked from Midtrans on the customer's return and before an unpaid order expires.
- Keys in `.env` (`MIDTRANS_SERVER_KEY`, `MIDTRANS_SANDBOX_SERVER_KEY`) through
  `config/commerce-midtrans.php`; the settings form shows only whether each is set.
- `MidtransClient` (bound with `bindIf`) so stores and tests can swap the SDK calls.
