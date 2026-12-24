<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Sunrice\Commerce\Health\HealthCheck;
use Sunrice\Commerce\Health\HealthResult;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Settings\StoreSettings;

/**
 * Midtrans on the dashboard's health card and in commerce:doctor:
 * "Not configured" while there is no key (fine while the method is off),
 * a warning when the method is switched on without one, in sandbox on a
 * production app, or down after repeated failures. It names the key that
 * notifications are checked with, never its value.
 */
class MidtransHealthCheck implements HealthCheck
{
    public function key(): string
    {
        return 'midtrans';
    }

    public function label(): string
    {
        return 'Midtrans payments';
    }

    public function run(): HealthResult
    {
        $method = app(PaymentManager::class)->get(Midtrans::key());
        $on = commerce_feature('midtrans') && (bool) app(StoreSettings::class)->get('payments.methods.midtrans.active', false);
        if (! $method instanceof Midtrans || ! $method->configured()) {
            return $on
                ? HealthResult::warning('Not configured: Midtrans is switched on but has no server key, so checkout doesn\'t offer it.', 'Add MIDTRANS_SANDBOX_SERVER_KEY (sandbox) or MIDTRANS_SERVER_KEY (live) to .env, then run php artisan config:cache.')
                : HealthResult::ok('Not configured.');
        }
        $checked = ' Notifications are checked with '.($method->hasSignatureKey() ? 'the signature key' : 'the server key').'.';
        if (! $on) {
            return HealthResult::ok('Configured, switched off.'.$checked);
        }
        if (($until = app(Outage::class)->until()) !== null) {
            return HealthResult::warning('Midtrans failed several times in a row: checkout offers the other payment methods until '.commerce_date($until, 'H:i').'.', 'Check status.midtrans.com and the log; it comes back by itself.');
        }
        if ($method->sandbox() && app()->isProduction()) {
            return HealthResult::warning('Midtrans is in sandbox mode: customers can\'t really pay.'.$checked, 'Switch off Sandbox in Settings → Store → Payments → Midtrans once MIDTRANS_SERVER_KEY is set.');
        }

        return HealthResult::ok(($method->sandbox() ? 'Sandbox.' : 'Live.').$checked);
    }
}
