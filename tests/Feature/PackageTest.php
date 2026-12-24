<?php

declare(strict_types=1);

use Illuminate\Support\ServiceProvider;
use Sunrice\Commerce\Commerce;
use Sunrice\Commerce\Features\FeatureRegistry;
use Sunrice\Commerce\Payments\Contracts\StartsCheckoutSession;
use Sunrice\Commerce\Payments\PaymentRegistry;
use Sunrice\CommerceMidtrans\Midtrans;
use Sunrice\CommerceMidtrans\MidtransClient;
use Sunrice\CommerceMidtrans\MidtransHttpClient;
use Sunrice\CommerceMidtrans\MidtransServiceProvider;

it('registers the midtrans module, off by default and needing payments', function () {
    $feature = app(FeatureRegistry::class)->get('midtrans');

    expect($feature)->not->toBeNull()
        ->and([$feature->group, $feature->requires, $feature->default])->toBe(['payments', ['payments'], false])
        ->and(app(Commerce::class)->active('midtrans'))->toBeFalse();
});

it('registers the method under the key midtrans, with the HTTP client', function () {
    expect(app(PaymentRegistry::class)->classes()['midtrans'] ?? null)->toBe(Midtrans::class)
        ->and(new Midtrans(app(MidtransClient::class)))->toBeInstanceOf(StartsCheckoutSession::class)
        ->and(app(MidtransClient::class))->toBeInstanceOf(MidtransHttpClient::class)
        ->and(app(MidtransClient::class)->installed())->toBeTrue();
});

it('reads the signature keys from .env in a store whose published config lacks them', function () {
    config(['commerce-midtrans' => ['server_key' => 'Mid-server-published', 'sandbox_server_key' => null]]);
    [$_SERVER['MIDTRANS_SIGNATURE_KEY'], $_SERVER['MIDTRANS_SANDBOX_SIGNATURE_KEY']] = ['live-signature', 'sandbox-signature'];
    try {
        (new MidtransServiceProvider(app()))->register();
    } finally {
        unset($_SERVER['MIDTRANS_SIGNATURE_KEY'], $_SERVER['MIDTRANS_SANDBOX_SIGNATURE_KEY']);
    }

    expect(config('commerce-midtrans'))->toMatchArray(['server_key' => 'Mid-server-published', 'signature_key' => 'live-signature', 'sandbox_signature_key' => 'sandbox-signature']);
});

it('reads its keys from config/commerce-midtrans.php, which can be published', function () {
    expect(config()->has('commerce-midtrans.server_key'))->toBeTrue()
        ->and(config()->has('commerce-midtrans.sandbox_server_key'))->toBeTrue()
        ->and(array_values(ServiceProvider::pathsToPublish(MidtransServiceProvider::class, 'commerce-midtrans-config')))->toBe([config_path('commerce-midtrans.php')]);
});
