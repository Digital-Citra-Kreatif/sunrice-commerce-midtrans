<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Orders\Models\Refund;
use Sunrice\Commerce\Payments\Contracts\StartsCheckoutSession;
use Sunrice\Commerce\Payments\Contracts\SupportsCancel;
use Sunrice\Commerce\Payments\Contracts\SupportsRefunds;
use Sunrice\Commerce\Payments\InvalidWebhook;
use Sunrice\Commerce\Payments\Methods\GatewayMethod;
use Sunrice\Commerce\Payments\Models\Payment;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentResult;
use Sunrice\Commerce\Payments\RefundResult;
use Sunrice\Commerce\Payments\WebhookEvent;
use Throwable;

/**
 * Midtrans Snap (redirect): cards, e-wallets, QRIS, virtual accounts and
 * more on Midtrans' payment page. Notifications are verified with
 * signature_key = SHA512(order_id + status_code + gross_amount + Signature
 * Secret Key) of the current mode. That key comes from
 * MIDTRANS_SIGNATURE_KEY (MIDTRANS_SANDBOX_SIGNATURE_KEY in sandbox mode);
 * without it the server key is used, from MIDTRANS_SERVER_KEY
 * (MIDTRANS_SANDBOX_SERVER_KEY), which also signs in to Midtrans' API.
 *
 * Safety nets on top of Commerce's (duplicates, out-of-order states, paid
 * after cancellation): a notification for another mode, currency or
 * amount is never recorded as paid; a payment page Commerce closes
 * (cancelled, expired, another method chosen) is expired at Midtrans too
 * (ClosePaymentPage); repeated failures take the method off checkout for a
 * while (Outage).
 */
class Midtrans extends GatewayMethod implements StartsCheckoutSession, SupportsCancel, SupportsRefunds
{
    public function __construct(protected MidtransClient $client) {}

    public static function key(): string
    {
        return 'midtrans';
    }

    public static function feature(): ?string
    {
        return 'midtrans';
    }

    public function label(): string
    {
        return 'Midtrans';
    }

    public function settingsSchema(): array
    {
        $fields = $this->gatewayFields(['sandbox' => [], 'live' => []]);
        // For staff: the names of the keys and the webhook address are in docs/setup.md.
        $fields[0]['instructions'] = $this->statusLine().' '.__('On: payments are only tests and no money is charged. Off: customers pay real money.');
        // The method runs in sandbox until it is switched off: the form must show that, not an "off" switch.
        $fields[0]['config'] = [...(array) ($fields[0]['config'] ?? []), 'default' => true];

        return $fields;
    }

    /** What the settings form says about the connection, in words for staff: connected or not, for tests or real payments, failing or not. */
    public function statusLine(): string
    {
        if (! $this->configured()) {
            return $this->sandbox()
                ? __('Midtrans isn\'t connected in test mode yet, so checkout doesn\'t offer it. Ask your developer to add the Midtrans test keys.')
                : __('Midtrans isn\'t connected for real payments yet, so checkout doesn\'t offer it. Ask your developer to add the live Midtrans keys.');
        }
        if (($until = app(Outage::class)->until()) !== null) {
            return __('Midtrans failed several times, so checkout offers the other payment methods until :time.', ['time' => commerce_date($until, 'j F Y H:i')]);
        }
        if (! $this->sandbox()) {
            return __('Midtrans is connected for real payments.');
        }

        return __('Midtrans is connected in test mode.').($this->configured(false) ? '' : ' '.__('Real payments aren\'t connected yet: ask your developer to add the live Midtrans keys before you switch this off.'));
    }

    /** The keys of a mode (null: the current one) are set. */
    public function configured(?bool $sandbox = null): bool
    {
        return $this->serverKey($sandbox) !== '' && $this->client->installed();
    }

    public function isAvailable(PaymentContext $ctx): bool
    {
        return parent::isAvailable($ctx) && ! app(Outage::class)->down();
    }

    protected function currencies(): array
    {
        return ['IDR'];
    }

    protected function serverKey(?bool $sandbox = null): string
    {
        return trim((string) config(($sandbox ?? $this->sandbox()) ? 'commerce-midtrans.sandbox_server_key' : 'commerce-midtrans.server_key'));
    }

    /** Whether the current mode has a signature key of its own (else notifications are checked with the server key). */
    public function hasSignatureKey(): bool
    {
        return $this->ownSignatureKeys() !== [];
    }

    /** @return array<int, string> more than one while a key is replaced: Midtrans can still send what it signed with the old one */
    protected function ownSignatureKeys(): array
    {
        $keys = config($this->sandbox() ? 'commerce-midtrans.sandbox_signature_key' : 'commerce-midtrans.signature_key');

        return array_filter(array_map(trim(...), explode(',', is_string($keys) ? $keys : '')), filled(...));
    }

    /**
     * Refuses a notification Midtrans didn't sign with one of this mode's keys.
     *
     * @param  array<mixed>  $data
     */
    protected function verify(array $data): void
    {
        foreach (['order_id', 'status_code', 'gross_amount', 'transaction_status', 'signature_key'] as $part) {
            if (! is_string($data[$part] ?? null)) {
                throw new InvalidWebhook("Not a Midtrans notification: {$part} is missing or not text.");
            }
        }
        $signed = false;
        foreach ($this->ownSignatureKeys() ?: array_filter([$this->serverKey()], filled(...)) as $key) {
            // Every key is compared, also after a match: the time taken tells nothing.
            $signed = hash_equals(hash('sha512', $data['order_id'].$data['status_code'].$data['gross_amount'].$key), $data['signature_key']) || $signed;
        }
        if (! $signed) {
            $this->logRefusedSignature();

            throw new InvalidWebhook('Invalid Midtrans signature.');
        }
    }

    /** What to look at, once an hour per mode: anybody can send notifications. */
    protected function logRefusedSignature(): void
    {
        $mode = $this->sandbox() ? 'SANDBOX_' : '';
        if (Cache::add("commerce-midtrans:refused-signature:{$mode}", true, 3600)) {
            logger()->warning("A Midtrans notification was refused: its signature doesn't match. Compare MIDTRANS_{$mode}SIGNATURE_KEY in .env (when empty, MIDTRANS_{$mode}SERVER_KEY is used) "
                .'with the Signature Secret Key in Midtrans\' dashboard, Settings → Access Keys, and check that the method\'s Sandbox switch fits that dashboard. Logged at most once an hour.');
        }
    }

    /** Midtrans takes whole rupiah. */
    protected function toGateway(int $amount): float|int
    {
        return (int) round(parent::toGateway($amount));
    }

    protected function createPayment(Order $order, Payment $payment, string $reference): array
    {
        $params = [
            'transaction_details' => ['order_id' => $reference, 'gross_amount' => $this->toGateway($payment->amount)],
            'customer_details' => array_filter(['first_name' => $order->customer_name, 'email' => $order->email, 'phone' => $order->phone]),
            'callbacks' => ['finish' => commerce_url('commerce.order.payment-return', ['key' => $order->order_key])],
        ];
        // Midtrans' clock is WIB; the offset makes the start time exact whatever the store's zone.
        if ($payment->expires_at !== null && $payment->expires_at->isFuture()) {
            $params['expiry'] = ['start_time' => now()->setTimezone('Asia/Jakarta')->format('Y-m-d H:i:s O'), 'unit' => 'minute',
                'duration' => max(1, (int) now()->diffInMinutes($payment->expires_at))];
        }
        try {
            $snap = $this->client->createTransaction($params, $this->serverKey(), ! $this->sandbox());
        } catch (Throwable $e) {
            app(Outage::class)->failed();
            logger()->warning('Midtrans payment page failed', ['reference' => $reference, 'code' => $e->getCode(), 'error' => $e->getMessage()]);

            throw $e;
        }
        app(Outage::class)->recovered();

        return ['url' => $snap['redirect_url'], 'meta' => ['snap_token' => $snap['token']]];
    }

    public function parseWebhook(Request $request): WebhookEvent
    {
        $data = (array) $request->json()->all();
        $this->verify($data);
        $payment = $this->paymentFor((string) $data['order_id']);
        // Signed with this mode's key, but the payment was made in the other mode: never let a test payment pay a live order.
        if ($payment !== null && isset($payment->meta['sandbox']) && (bool) $payment->meta['sandbox'] !== $this->sandbox()) {
            throw new InvalidWebhook('The payment was made in Midtrans\' '.($payment->meta['sandbox'] ? 'sandbox' : 'live').' mode.');
        }
        $result = $this->result($data, $payment);
        $id = (string) ($data['transaction_id'] ?? $data['order_id']);
        if ($result === null) {
            // Noted on the order's timeline; answered 200 so Midtrans stops resending it. Staff decide.
            return new WebhookEvent("{$id}:mismatch:".hash('crc32b', (string) ($data['gross_amount'] ?? '').($data['currency'] ?? '')), (string) $data['order_id'], PaymentResult::pending((string) $data['order_id']));
        }
        // One event per transaction status (and refunded total): the same notification twice is a duplicate.
        $event = implode(':', array_filter([$id, $data['transaction_status'], $data['fraud_status'] ?? null,
            in_array($data['transaction_status'], ['refund', 'partial_refund'], true) ? $this->refunded($data) : null], fn ($v) => $v !== null && $v !== ''));

        return new WebhookEvent($event, (string) $data['order_id'], $result);
    }

    public function check(Payment $payment): PaymentResult
    {
        if ($payment->reference === null) {
            return PaymentResult::pending();
        }
        [$key, $production] = $this->credentials($payment);
        try {
            $data = $this->client->status($payment->reference, $key, $production);
        } catch (MidtransException $e) {
            if ($e->getCode() === 404) {
                return PaymentResult::pending($payment->reference); // the customer never chose a payment channel
            }
            throw $e;
        }

        return $this->result($data, $payment) ?? PaymentResult::pending($payment->reference);
    }

    public function checkoutStatus(Payment $payment): ?PaymentResult
    {
        if ($payment->reference === null) {
            return null;
        }
        [$key, $production] = $this->credentials($payment);
        try {
            $data = $this->client->status($payment->reference, $key, $production);
        } catch (MidtransException $error) {
            if ($error->getCode() === 404) {
                return null;
            }

            throw $error;
        }
        if (! isset($data['transaction_status'])) {
            throw new RuntimeException('Midtrans did not return a transaction status.');
        }

        return $this->result($data, $payment) ?? throw new RuntimeException('Midtrans returned an unexpected payment amount.');
    }

    public function cancelCheckoutSession(Payment $payment): bool
    {
        $token = $payment->meta['snap_token'] ?? null;
        if (! is_string($token) || $token === '') {
            return false;
        }
        [$key, $production] = $this->credentials($payment);

        return $this->client->cancelSnap($token, $key, $production);
    }

    /**
     * Closes the payment's page at Midtrans: a transaction the customer
     * started is expired, a Snap page they never used is cancelled. Nothing
     * to do when it's gone already; a settled transaction can't be expired
     * (Commerce records a late payment as paid after cancellation).
     */
    public function cancel(Payment $payment): void
    {
        if ($payment->reference === null) {
            return;
        }
        [$key, $production] = $this->credentials($payment);
        try {
            $this->client->expire($payment->reference, $key, $production);

            return;
        } catch (MidtransException $e) {
            if (in_array($e->getCode(), [401, 403], true)) {
                // The key has ended, or lacks "Expire transaction". It may still cancel the page below.
                logger()->warning('Midtrans refused the server key for expiring a transaction: check its permissions and expiry date', ['reference' => $payment->reference, 'code' => $e->getCode()]);
            } elseif ($e->getCode() !== 404) {
                if ($e->unavailable()) {
                    throw $e;   // the job tries again
                }
                logger()->info('Midtrans did not expire a transaction', ['reference' => $payment->reference, 'code' => $e->getCode(), 'error' => $e->getMessage()]);

                return;
            }
        }
        if (is_string($token = $payment->meta['snap_token'] ?? null) && $token !== '') {
            $this->client->cancelSnap($token, $key, $production);
        }
    }

    /**
     * Refunds through Midtrans (cards, GoPay, ShopeePay, QRIS and other
     * channels Midtrans can refund). Bank transfers and convenience stores
     * can't be refunded by Midtrans: the refund fails with a clear message
     * and staff refund it themselves, then record it as a manual refund.
     */
    public function refund(Payment $payment, int $amount, string $reason): RefundResult
    {
        if ($payment->reference === null) {
            return new RefundResult(false, null, 'This payment has no Midtrans transaction.');
        }
        [$key, $production] = $this->credentials($payment);
        $type = (string) ($payment->meta['last_result']['payment_type'] ?? '');
        if ($type === '') {
            try {
                $type = (string) ($this->client->status($payment->reference, $key, $production)['payment_type'] ?? '');
            } catch (MidtransException) {
                // Let the refund call answer.
            }
        }
        if (in_array($type, ['bank_transfer', 'echannel', 'cstore', 'permata'], true)) {
            return new RefundResult(false, null, __('Midtrans can\'t refund :type payments. Transfer the money back yourself and record it as a manual refund.', ['type' => str_replace('_', ' ', $type)]));
        }
        // Stable for the same refund: a retry of it can't refund twice.
        $refundKey = 'sr'.substr(hash('sha256', $payment->id.':'.$payment->refunded_amount.':'.$amount), 0, 30);
        try {
            $response = $this->client->refund($payment->reference, ['refund_key' => $refundKey, 'amount' => (int) $this->toGateway($amount), 'reason' => mb_substr($reason, 0, 255)], $key, $production);
        } catch (MidtransException $e) {
            logger()->warning('Midtrans refund refused', ['reference' => $payment->reference, 'code' => $e->getCode(), 'error' => $e->getMessage()]);

            return new RefundResult(false, null, $e->unavailable() ? 'Midtrans could not be reached. Try the refund again in a few minutes.' : $e->getMessage());
        }

        return new RefundResult(true, (string) ($response['refund_key'] ?? $refundKey), null, Arr::except($response, ['signature_key']));
    }

    /**
     * The server key and environment of the mode the payment was made in.
     *
     * @return array{string, bool}
     */
    protected function credentials(Payment $payment): array
    {
        $sandbox = (bool) ($payment->meta['sandbox'] ?? $this->sandbox());
        $key = $this->serverKey($sandbox);
        if ($key === '') {
            throw new RuntimeException('Midtrans has no key for this payment\'s mode ('.($sandbox ? 'MIDTRANS_SANDBOX_SERVER_KEY' : 'MIDTRANS_SERVER_KEY').').');
        }

        return [$key, ! $sandbox];
    }

    /**
     * Maps a notification or status response (null: paid, but not the payment's amount or currency).
     *
     * @param  array<string, mixed>  $data
     */
    protected function result(array $data, ?Payment $payment): ?PaymentResult
    {
        $reference = (string) ($data['order_id'] ?? $payment?->reference);
        $raw = Arr::only($data, ['transaction_id', 'transaction_status', 'fraud_status', 'payment_type', 'gross_amount', 'currency', 'status_code',
            'transaction_time', 'settlement_time', 'expiry_time', 'va_numbers', 'bank', 'store', 'issuer', 'acquirer', 'masked_card', 'card_type']);
        $at = $this->time($data['settlement_time'] ?? $data['transaction_time'] ?? null, 'Asia/Jakarta');
        $paid = function () use ($data, $payment, $reference, $at, $raw): ?PaymentResult {
            $currency = strtoupper((string) ($data['currency'] ?? 'IDR'));
            if ($payment !== null && $currency !== strtoupper((string) ($payment->currency ?: 'IDR'))) {
                $this->noteMismatch($payment, $this->fromGateway((float) ($data['gross_amount'] ?? 0)), $reference.' '.$currency);

                return null;
            }

            return $this->paidResult($payment, (float) ($data['gross_amount'] ?? 0), $reference, $at, $raw);
        };

        return match ((string) ($data['transaction_status'] ?? '')) {
            'settlement' => $paid(),
            'capture' => match ((string) ($data['fraud_status'] ?? 'accept')) {
                'accept' => $paid(),
                'deny' => PaymentResult::failed($reference, $raw),
                default => PaymentResult::pending($reference), // challenge: approve or deny it in the Midtrans dashboard
            },
            'deny', 'cancel', 'failure' => PaymentResult::failed($reference, $raw),
            'expire' => new PaymentResult('expired', null, $reference, $at, $raw),
            'refund', 'partial_refund' => $this->refundResult($data, $payment, $reference),
            default => PaymentResult::pending($reference),
        };
    }

    /**
     * A refund made in Midtrans' dashboard: what Midtrans refunded beyond what
     * Commerce knows. While a refund staff started in Commerce is still on its
     * way, its own notification is left to that refund (not counted twice).
     *
     * @param  array<string, mixed>  $data
     */
    protected function refundResult(array $data, ?Payment $payment, string $reference): PaymentResult
    {
        if ($payment !== null && Refund::query()->where('order_id', $payment->order_id)->where('method', 'gateway')->where('status', 'pending')->exists()) {
            return PaymentResult::pending($reference);
        }
        $more = $this->fromGateway($this->refunded($data)) - (int) $payment?->refunded_amount;

        return $more > 0 ? PaymentResult::refunded($more, $reference) : PaymentResult::pending($reference);
    }

    /**
     * The total refunded so far, in rupiah.
     *
     * @param  array<string, mixed>  $data
     */
    protected function refunded(array $data): float
    {
        $refunds = array_filter((array) ($data['refunds'] ?? []), 'is_array');

        return $refunds !== [] ? (float) array_sum(array_map(fn (array $r) => (float) ($r['refund_amount'] ?? 0), $refunds)) : (float) ($data['refund_amount'] ?? 0);
    }
}
