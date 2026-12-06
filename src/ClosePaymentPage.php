<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Sunrice\Commerce\Payments\Events\PaymentRecorded;
use Sunrice\Commerce\Payments\PaymentManager;

/**
 * When Commerce closes a Midtrans payment (the customer chose another
 * method on the pay page, the order was cancelled or expired), its
 * transaction is expired at Midtrans too, so the old page can't take money
 * the order no longer expects. Queued, retried while Midtrans is down.
 */
class ClosePaymentPage implements ShouldQueue
{
    use InteractsWithQueue;

    public int $tries = 4;

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [30, 120, 600];
    }

    /** Only this gateway's closed payments become jobs. */
    public function shouldQueue(PaymentRecorded $event): bool
    {
        return $event->payment->method === Midtrans::key() && in_array($event->result->status, ['cancelled', 'expired'], true);
    }

    public function handle(PaymentRecorded $event): void
    {
        $payment = $event->payment->fresh() ?? $event->payment;
        if ($payment->method !== Midtrans::key() || ! in_array($event->result->status, ['cancelled', 'expired'], true)
            || ! in_array($payment->status, ['cancelled', 'expired'], true) || $payment->reference === null) {
            return;
        }
        $method = app(PaymentManager::class)->get(Midtrans::key());
        if ($method instanceof Midtrans) {
            $method->cancel($payment);
        }
    }
}
