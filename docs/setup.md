# Midtrans: setup, webhooks and go-live

A store-owner's checklist for `sunrice/commerce-midtrans` 0.3: sandbox first, then live. The
README explains how the method works; this page is what to do, in order.

## 1. Install (the developer)

```bash
composer require sunrice/commerce-midtrans:^0.3
php artisan config:cache
```

Nothing else: the provider is discovered, there are no migrations. Until a key is set the method
stays hidden at checkout and the dashboard's health card says **Midtrans payments: Not
configured**.

## 2. Sandbox keys

1. Sign in to the **sandbox** dashboard: <https://dashboard.sandbox.midtrans.com>.
2. **Settings → Access Keys**: copy the **Server Key** (`SB-Mid-server-…`). The Client Key isn't
   needed (Snap runs as a redirect).
3. Put it in the site's `.env` (never in the admin, never in chat or email):

   ```dotenv
   MIDTRANS_SANDBOX_SERVER_KEY=SB-Mid-server-…
   MIDTRANS_SANDBOX_SIGNATURE_KEY=…
   ```

   The second is the **Signature Secret Key** on the same page. It may stay empty while it is the same
   as the server key (README: [The signature key](../README.md#the-signature-key)).

4. `php artisan config:cache`.

## 3. Notification URL (paste in the dashboard)

Sandbox dashboard → **Settings → Payment → Notification URL** (Midtrans also calls it "Payment
Notification URL"):

```
https://<your-store>/commerce/webhooks/midtrans
```

For Furnishop staging: `https://furnishop.stag.demo-ku.com/commerce/webhooks/midtrans`.

Leave **Finish / Unfinish / Error Redirect URL** empty: each transaction sends the shopper back to
`/order/{key}/payment/return` itself. The live dashboard has its own Notification URL: set the same
address there before going live.

## 4. Switch it on

1. Admin → Settings → Store → **Features**: turn on **Midtrans** (group Payments).
2. Settings → Store → **Payments → Midtrans**: switch it on, keep **Sandbox (test mode)** on, set the
   title and the instructions (Indonesian and English). The help text under the switch says
   "Configured (sandbox)" and which keys are set (never their values).
3. Settings → Store → Payments: drag the methods into the order shoppers should see them. Put
   Midtrans first and Xendit second for "Midtrans primary, Xendit backup" (see Failover).

## 5. Test in sandbox

Place orders on the storefront and pay with Midtrans' simulators
(<https://simulator.sandbox.midtrans.com>) and test cards (`4811 1111 1111 1114`, any future date,
CVV `123`, OTP `112233`). Check each of these:

| Try | Expected |
| --- | --- |
| BCA virtual account, pay in the simulator | Order → Processing, Paid; "payment received" email |
| Pay the same VA again / resend the notification from the dashboard | Nothing changes (duplicate) |
| Let a VA expire (or Cancel order on My Account) | Order cancelled, stock back; the Midtrans transaction is expired too |
| GoPay / QRIS, then refund part of it from the order page (Refund → through Midtrans) | Refund recorded once; Midtrans' refund notification doesn't count it twice |
| Card with fraud challenge | Order waits; accept or deny it in the dashboard |

Every notification is logged in `commerce_webhook_calls` (see the README's Troubleshooting).

## 6. Go-live checklist

- [ ] Midtrans account activated for production, the payment channels you want enabled.
- [ ] `MIDTRANS_SERVER_KEY=Mid-server-…` and `MIDTRANS_SIGNATURE_KEY=…` (production) in `.env`, then
      `php artisan config:cache`. With a limited server key: its
      [permissions](../README.md#permissions-of-the-server-key) and end date.
- [ ] Live dashboard → Settings → Payment → Notification URL = `https://<your-store>/commerce/webhooks/midtrans`.
- [ ] Settings → Store → Payments → Midtrans: **Sandbox off**. The help text says "Configured (live)".
- [ ] The scheduler runs (`* * * * * php artisan schedule:run`): it asks Midtrans about payments
      whose notification was lost before their order expires.
- [ ] The queue worker runs: closing a cancelled payment's Midtrans page is a queued job.
- [ ] One real small payment and its refund, end to end.
- [ ] Health card / `php artisan commerce:doctor`: "Midtrans payments: Live", with the key that notifications
      are checked with.

Payments made in sandbox stay sandbox payments: after the switch, a sandbox notification for them
is refused (a test payment can never pay a live order).

## Failover

When Midtrans can't open a payment page (it's down, times out, or refuses the key), the shopper sees
"Midtrans isn't responding right now. Choose another payment method or try again in a few minutes.
You haven't been charged." (Commerce ≥ 0.6.58) and can pick the next method. After 3 failures within
5 minutes Midtrans is taken off checkout for 5 minutes, so shoppers only see the methods that work
(Xendit, bank transfer…); it comes back by itself, and the health card says so meanwhile. Tune it
with `MIDTRANS_FAILOVER_THRESHOLD` (0 = off) and `MIDTRANS_FAILOVER_COOLDOWN` (seconds).

No double charge: one Midtrans order id is one transaction; a page that was never created can't be
paid; when the shopper switches to another method on the pay page, or the order is cancelled, the
old Midtrans page is expired; and a payment that still arrives on a closed order is recorded with a
"paid after cancellation" note and an email to staff to refund it.

## Timeouts and retries

Calls to Midtrans connect within 5 s and finish within 15 s, and are retried twice on no answer or a
server error (`MIDTRANS_CONNECT_TIMEOUT`, `MIDTRANS_TIMEOUT`, `MIDTRANS_RETRIES`). Refunds are not
retried blindly (each carries an idempotent `refund_key`). Errors are logged with the payment
reference and Midtrans' status code, never the server key.
