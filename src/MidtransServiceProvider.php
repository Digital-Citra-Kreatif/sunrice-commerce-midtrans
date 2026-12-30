<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Illuminate\Support\Facades\Event;
use Spatie\LaravelPackageTools\Package;
use Spatie\LaravelPackageTools\PackageServiceProvider;
use Sunrice\Commerce\Facades\Commerce;
use Sunrice\Commerce\Features\Feature;
use Sunrice\Commerce\Payments\Events\PaymentRecorded;

/**
 * The Midtrans module, payment method and health check for Sunrice
 * Commerce. Keys come from config/commerce-midtrans.php (.env); the HTTP
 * client can be swapped in the container.
 */
class MidtransServiceProvider extends PackageServiceProvider
{
    public function configurePackage(Package $package): void
    {
        $package->name('commerce-midtrans')
            ->hasConfigFile();
    }

    public function packageRegistered(): void
    {
        $this->app->bindIf(MidtransClient::class, MidtransHttpClient::class);
        $this->app->singleton(Outage::class, fn () => new Outage('midtrans'));
    }

    public function packageBooted(): void
    {
        // The settings form's status line, the Features line and refund messages in the panel's language (Indonesian ships).
        $this->loadJsonTranslationsFrom(__DIR__.'/../resources/lang');
        Commerce::registerFeature(new Feature('midtrans', 'payments', 'Midtrans', 'Customers pay by card, e-wallet, QRIS or virtual account on Midtrans\' payment page. Needs a Midtrans account.',
            ['payments'], ['shop', 'quote'], default: false));
        Commerce::registerPaymentMethod(Midtrans::class);
        Commerce::registerHealthCheck(MidtransHealthCheck::class);
        Event::listen(PaymentRecorded::class, ClosePaymentPage::class);
    }
}
