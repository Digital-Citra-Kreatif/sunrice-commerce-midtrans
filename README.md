# Sunrice Commerce Midtrans

[Midtrans Snap](https://midtrans.com) payments for [Sunrice Commerce](https://github.com/Digital-Citra-Kreatif/sunrice-commerce):
the customer is sent to Midtrans' payment page and picks a card, e-wallet, QRIS, virtual account or
other channel there. Notifications are verified, mapped to the payment's state and recorded by
commerce; the order follows.

Requirements: PHP 8.4+, Laravel 13, Sunrice Commerce 0.6 (`sunrice/commerce` `^0.6`, on Sunrice
0.8), a store in IDR. No SDK: the package talks to Midtrans' API with Laravel's HTTP client.

**Setting it up for a store (sandbox keys, the URL to paste in Midtrans' dashboard, the go-live
checklist): [docs/setup.md](docs/setup.md).**

## Contents

- [Install](#install)
- [Keys](#keys)
  - [The signature key](#the-signature-key)
  - [Permissions of the server key](#permissions-of-the-server-key)
  - [Replacing a key](#replacing-a-key)
- [The notification URL](#the-notification-url)
- [Switching it on](#switching-it-on)
- [Sandbox](#sandbox)
- [How it works](#how-it-works)
- [Status mapping](#status-mapping)
- [Refunds](#refunds)
- [The scheduler](#the-scheduler)
- [Deposits](#deposits)
- [Troubleshooting](#troubleshooting)
- [Configuration](#configuration)
- [Testing your store](#testing-your-store)

## Returning to checkout from Snap

With a Commerce version that supports hosted checkout sessions, shoppers who go back before
starting payment return to their saved checkout after Midtrans cancels the unused Snap session.
When Midtrans confirms a pending or paid transaction, Commerce places the order using the original
checkout totals. Older Commerce versions open Snap after placing the order.

## Install

```bash
composer require sunrice/commerce-midtrans
```

The service provider is discovered by Laravel. It adds the `midtrans` module and the `midtrans`
payment method to commerce.

## Keys

The package needs the **Server Key**, and the **Signature Secret Key** once the two differ. Snap runs
as a redirect, so the client key is not used.
Copy it from the Midtrans dashboard ([dashboard.sandbox.midtrans.com](https://dashboard.sandbox.midtrans.com)
for sandbox, [dashboard.midtrans.com](https://dashboard.midtrans.com) for production), Settings →
Access Keys, into `.env`:

```dotenv
MIDTRANS_SANDBOX_SERVER_KEY=SB-Mid-server-…
MIDTRANS_SERVER_KEY=Mid-server-…
```

Keys stay in `.env`, never in the store settings. The settings form says only whether
Midtrans is connected. After editing `.env`, run `php artisan config:cache` (`config:clear` if you don't cache it).

> The dashboard menu paths here (Settings → Access Keys, Settings → Payment → Notification URL)
> come from the original commerce implementation and were not checked against Midtrans' live
> dashboard or documentation. If a menu has moved, look for "Access Keys" and "Notification URL" in the
> dashboard's settings, and see [docs.midtrans.com](https://docs.midtrans.com).

### The signature key

Since 28 October 2026 Midtrans signs its notifications with a key of their own, the **Signature Secret
Key** ([Access Keys](https://docs.midtrans.com/docs/access-keys)). Copy it from the same page:

```dotenv
MIDTRANS_SANDBOX_SIGNATURE_KEY=…
MIDTRANS_SIGNATURE_KEY=…
```

Left empty, notifications are checked with the server key of the same mode. That is right for an
account from before that date, whose two keys start out the same, until it uses a new server key or
regenerates the signature key. An account whose two keys differ must set it. Once it is set, the server
key no longer counts for notifications. The health check "Midtrans payments" says which of the two is
used.

### Permissions of the server key

A server key can have limited permissions and an end date. The package needs these:

| Permission | Level | For |
| --- | --- | --- |
| Snap Checkout | Write | Opening the payment page, and cancelling one that wasn't used |
| Core API | Read | Asking for a payment's status |
| Expire transaction | Write | Closing the payment of a cancelled or expired order |
| Refund transaction | Write | Refunds from the store's admin |

Payment Link, Invoicing and Subscriptions can stay at None. The levels follow Midtrans' description of
the permissions and were not tried with a limited key; Midtrans doesn't say whether cancelling an
unused page also needs **Cancel transaction**. Try a limited key in sandbox first: a payment, a
cancelled order and a refund. Midtrans answers `403` when a permission is missing, which the log shows
as a failed call. A key with an end date stops working after that date, and nothing in the store warns
beforehand: note the date, or choose **No expiry**.

### Replacing a key

**The server key**, without missing a notification:

1. Set the signature key first, if it is empty: copy the current Signature Secret Key into
   `MIDTRANS_SIGNATURE_KEY` and rebuild the config cache. The health check now says "the signature key".
2. Generate the new server key, put it in `MIDTRANS_SERVER_KEY` and rebuild the config cache.
3. Open a payment page to try it, then revoke the old key in the dashboard.

**The signature key**: notifications signed with the old key still arrive for a while, mostly ones
Midtrans sends again. Accept both meanwhile, with a comma between:

1. Make sure the current key is in `MIDTRANS_SIGNATURE_KEY`, also when it is the same as the server key.
2. Click **Regenerate**, and at once add the new key: `MIDTRANS_SIGNATURE_KEY=new,old`. Rebuild the
   config cache. A notification that came in between was refused; Midtrans sends it again after about
   2 and 10 minutes, and [the scheduler](#the-scheduler) asks for the status before an order expires.
3. Remove the old key after a day: Midtrans repeats a notification for some hours at most.

In sandbox the same goes for `MIDTRANS_SANDBOX_SIGNATURE_KEY` and `MIDTRANS_SANDBOX_SERVER_KEY`. If
the config is cached, also restart the queue workers (`php artisan queue:restart`) after a new server
key: a running worker keeps the old one.

## The notification URL

In each dashboard, sandbox and production, set the **Payment Notification URL** (Settings →
Payment → Notification URL) to:

```
https://<your-store>/commerce/webhooks/midtrans
```

This is commerce's webhook route for the method key `midtrans`. The Finish URL needs no setting:
each transaction sends the customer back to `/order/{key}/payment/return`.

## Switching it on

1. Settings → Store → **Features**: switch on **Midtrans** (group Payments). It needs the
   `payments` module and is off by default.
2. Settings → Store → **Payments**: switch on the method, set its title and instructions per
   language, and choose sandbox or production.

The method is offered at checkout only when the store currency is IDR and the server key for the
current mode is set.

## Sandbox

**Sandbox (test mode)** is on until you switch it off. On, the method uses
`MIDTRANS_SANDBOX_SERVER_KEY` and Midtrans' sandbox; off, `MIDTRANS_SERVER_KEY` and production. The
[signature key](#the-signature-key) follows the same switch.
The switch's help text says whether Midtrans is connected in the saved mode, and whether real payments
still need their key. Each payment remembers whether it was made in sandbox (`meta.sandbox`).

Pay in sandbox with Midtrans' test cards and simulators, then switch the method to production when
the production key and notification URL are in place.

## How it works

- At checkout (and on the pay page) the method creates a Snap transaction once per payment: order
  id `{order number}-{payment id}-{random}`, the payment's amount in whole rupiah, the customer's
  name, email and phone, the finish URL, and an expiry at the payment deadline. The redirect URL
  and Snap token are stored on the payment. Paying again with the same method reuses the page; the
  order page and the "order received" email link to it while the payment is pending.
- Notifications are verified with `signature_key` = SHA-512 of `order_id`, `status_code`,
  `gross_amount` and the [signature key](#the-signature-key) of the current mode (the server key when
  none is set). A bad signature, a missing part, or a notification
  for a payment made in the other mode (a sandbox payment after going live), answers `400` (logged
  `failed`).
- A signed notification whose amount or currency isn't the payment's (under- or overpaid) is never
  recorded as paid: the order's timeline notes both amounts once, and the call answers `200`
  (logged `ignored`) so Midtrans stops resending it. Staff check the dashboard and mark the order
  paid if the money arrived.
- Commerce ignores what can't move a payment forward, so a late `pending` or `expire` after
  `settlement` changes nothing, and a `settlement` after the order expired is recorded as "paid after
  cancellation" (staff are emailed to refund or reinstate it).
- When Commerce closes a payment (cancelled order, expired deadline, another method chosen on the
  pay page) a queued job expires the Midtrans transaction, or cancels the unused Snap page.
- Repeated failures to open Snap take the method off checkout for a while (failover, see
  [docs/setup.md](docs/setup.md#failover)).
- The event id is the transaction id with the status (and fraud status, and refunded total), so a
  repeated notification is a duplicate and changes nothing.
- When the customer comes back, and once before an unpaid order expires, the method asks Midtrans
  for the status (`GET /v2/{order_id}/status`) instead of trusting the query string. A transaction
  Midtrans doesn't know yet (the customer never chose a channel) stays pending.

## Status mapping

| `transaction_status` | Result |
| --- | --- |
| `settlement`; `capture` with `fraud_status` `accept` | paid |
| `pending`; `capture` with `challenge` (accept or deny it in the dashboard) | pending |
| `deny`, `cancel`, `failure`; `capture` with `deny` | failed |
| `expire` | expired (the order is cancelled) |
| `refund`, `partial_refund` | refunded, by the refunded total |

Paid times come from `settlement_time` (or `transaction_time`), read in Asia/Jakarta time.

## Refunds

- **From the store's admin** (order → Refund, through the payment provider): the method calls
  Midtrans' refund API with an idempotent `refund_key`, for channels Midtrans can refund (cards,
  GoPay, ShopeePay, QRIS and other e-wallets). Bank transfers and convenience-store payments can't be
  refunded by Midtrans: the refund is refused with that message, nothing is recorded, and staff
  transfer the money back and record a manual refund.
- **From the Midtrans dashboard**: Midtrans sends a `refund` or `partial_refund` notification and the
  method records what Midtrans refunded beyond what the payment already has, so each refund is
  counted once (a refund the admin started is left to that refund).

## The scheduler

Run Laravel's scheduler, which runs commerce's `commerce:tick` every minute:

```cron
* * * * * cd /path/to/site && php artisan schedule:run >> /dev/null 2>&1
```

It is the safety net for webhooks. When an unpaid payment's deadline passes, `commerce:tick` first
asks Midtrans for its status, so a payment whose notification was lost is still recorded as paid.
Only a payment that is still unpaid then expires, which cancels the order. Without the scheduler, a
lost notification leaves the order unpaid and unpaid orders never expire.

## Deposits

When an extension asks for a deposit (commerce's
[Deposits](https://github.com/Digital-Citra-Kreatif/sunrice-commerce/blob/main/docs/payments.md#deposits),
Sunrice Commerce 0.3), the deposit and the balance are two separate payments, each with its own
Midtrans Snap transaction for its own amount. The deposit is charged at checkout, the balance when
the customer pays it from the order page. A notification for the balance with the deposit's amount,
or the reverse, is refused like any other wrong amount. An expired balance leaves the order open and
Partially paid.

## Troubleshooting

Commerce stores every call to `/commerce/webhooks/midtrans` in the `commerce_webhook_calls` table
(kept 90 days, `commerce.webhooks.keep_calls_days`). The admin has no page for it, so query it:

```sql
SELECT received_at, status, error, event_id, payment_id
FROM commerce_webhook_calls WHERE method = 'midtrans' ORDER BY id DESC LIMIT 20;
```

| `status` | Meaning |
| --- | --- |
| `processed` | Verified and recorded: the payment (and order) changed. |
| `ignored` | Verified, but nothing to change: a duplicate, a status the payment already has, or an unknown reference (`error` says which). |
| `failed` | Refused with `400` (`error` says why), or failed while recording with `500` (Midtrans retries). |

If a payment doesn't update:

- **No rows at all**: Midtrans isn't calling the store. Check that the notification URL is set in
  the dashboard for the mode you're paying in (test and live are separate), that it is reachable
  from the internet, and that the Payments and Midtrans modules are on (a module that's off answers
  `404`).
- **`failed`, signature**: the key notifications are checked with isn't the Signature Secret Key in the
  dashboard. The server key was replaced or the signature key regenerated and
  `MIDTRANS_SIGNATURE_KEY` (`MIDTRANS_SANDBOX_SIGNATURE_KEY`) wasn't set, a key belongs to the other
  mode, or the method's **Sandbox** switch doesn't match the dashboard you're paying in. The log says
  this too, at most once an hour. After editing `.env`, clear the config cache
  (`php artisan config:clear`).
- **`failed`, "Not a Midtrans notification"**: a part that every notification has is missing. Someone
  else called the URL. Nothing to do.
- **`403` in the log**: the server key lacks a permission, see
  [Permissions of the server key](#permissions-of-the-server-key).
- **`ignored` with a timeline note about the amount**: Midtrans reported a different amount or
  currency from the payment's, and the payment stays unpaid. Check the transaction in the dashboard,
  then mark the order paid by hand if the money arrived.
- **`failed`, "made in Midtrans' sandbox mode"**: a notification for a test payment after the store
  went live (or the reverse). Nothing to do.
- **`ignored`, unknown reference**: the notification is for a transaction this store didn't create
  (another site on the same Midtrans account, or a dashboard test).
- **No change after the customer paid**: wait for the notification or the scheduler's check (see
  [The scheduler](#the-scheduler)). A `capture` with `fraud_status` `challenge` waits for you to
  accept or deny it in the Midtrans dashboard.

## Configuration

`config/commerce-midtrans.php` (key `commerce-midtrans`); publish it with
`php artisan vendor:publish --tag=commerce-midtrans-config`.

| Key | Default | |
| --- | --- | --- |
| `commerce-midtrans.server_key` | `env('MIDTRANS_SERVER_KEY')` | Production server key |
| `commerce-midtrans.sandbox_server_key` | `env('MIDTRANS_SANDBOX_SERVER_KEY')` | Sandbox server key |
| `commerce-midtrans.signature_key` | `env('MIDTRANS_SIGNATURE_KEY')` | Production signature key, several with a comma between; empty = the server key |
| `commerce-midtrans.sandbox_signature_key` | `env('MIDTRANS_SANDBOX_SIGNATURE_KEY')` | Sandbox signature key, the same way |
| `commerce-midtrans.http.connect_timeout` / `.timeout` | `5` / `15` (`MIDTRANS_CONNECT_TIMEOUT`, `MIDTRANS_TIMEOUT`) | Seconds |
| `commerce-midtrans.http.retries` | `2` (`MIDTRANS_RETRIES`) | Quick retries on no answer or a 5xx (not refunds) |
| `commerce-midtrans.failover.threshold` | `3` (`MIDTRANS_FAILOVER_THRESHOLD`) | Failed pages within `window` (300 s) that take the method off checkout; `0` = never |
| `commerce-midtrans.failover.cooldown` | `300` (`MIDTRANS_FAILOVER_COOLDOWN`) | Seconds off checkout |

## Testing your store

The calls go through `Sunrice\CommerceMidtrans\MidtransClient` (bound with `bindIf` to
`MidtransHttpClient`, Laravel's HTTP client), so `Http::fake()` works, or bind your own in the
container to test without the network:

```php
app()->instance(MidtransClient::class, new FakeMidtransClient);
```

This package's own tests do both: `tests/Feature/MidtransTest.php` with a fake client,
`tests/Feature/ProductionTest.php` with `Http::fake()` and Midtrans' documented payloads
(`tests/Fixtures/midtrans`), `tests/Feature/SignatureKeyTest.php` for the signature keys. Run them with `composer test`,
`composer lint` and `composer analyse`.

## License

MIT. See [LICENSE](LICENSE).
