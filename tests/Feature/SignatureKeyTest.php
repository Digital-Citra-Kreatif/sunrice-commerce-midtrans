<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Sunrice\Commerce\Features\Actions\ToggleFeature;
use Sunrice\Commerce\Payments\InvalidWebhook;
use Sunrice\Commerce\Payments\Models\Payment;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Payments\WebhookEvent;
use Sunrice\Commerce\Settings\StoreSettings;
use Sunrice\CommerceMidtrans\Midtrans;
use Sunrice\CommerceMidtrans\MidtransHealthCheck;

/*
 * The Signature Secret Key (docs.midtrans.com/docs/access-keys): which keys a
 * notification may be signed with, what is refused, and what staff are told.
 */

beforeEach(function () {
    config(['commerce-midtrans.server_key' => 'live-server', 'commerce-midtrans.sandbox_server_key' => 'sandbox-server',
        'commerce-midtrans.signature_key' => null, 'commerce-midtrans.sandbox_signature_key' => null, 'commerce-midtrans.http.retries' => 0]);
    Http::preventStrayRequests();
});

/** The method as it runs in this mode. */
function mtMethod(bool $sandbox = true): Midtrans
{
    app(ToggleFeature::class)->handle('midtrans', true);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => true, 'sandbox' => $sandbox, 'title' => ['id' => 'Midtrans']]]]);
    app()->forgetScopedInstances();

    return app(PaymentManager::class)->get('midtrans');
}

/** @return array<string, mixed> a settlement signed with this key */
function mtSigned(string $key, array $overrides = []): array
{
    return ['order_id' => 'A-1', 'status_code' => '200', 'gross_amount' => '60000.00', 'transaction_id' => 'tx-1', 'transaction_status' => 'settlement',
        'signature_key' => hash('sha512', 'A-120060000.00'.$key), ...$overrides];
}

function mtParse(array $data, bool $sandbox = true): WebhookEvent
{
    return mtMethod($sandbox)->parseWebhook(Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode($data)));
}

/** Whether a notification signed with this key is taken. */
function mtTakes(string $key, bool $sandbox = true): bool
{
    try {
        return mtParse(mtSigned($key), $sandbox)->reference === 'A-1';
    } catch (InvalidWebhook) {
        return false;
    }
}

it('checks notifications with the server key while no signature key is set', function (mixed $empty) {
    config(['commerce-midtrans.signature_key' => $empty, 'commerce-midtrans.sandbox_signature_key' => $empty]);

    expect([mtTakes('sandbox-server'), mtTakes('live-server')])->toBe([true, false])
        ->and([mtTakes('live-server', sandbox: false), mtTakes('sandbox-server', sandbox: false)])->toBe([true, false]);
})->with([null, '', ' , ']);

it('checks them with the signature key of its mode once that is set, and no longer with the server key', function () {
    config(['commerce-midtrans.signature_key' => 'live-signature', 'commerce-midtrans.sandbox_signature_key' => 'sandbox-signature']);

    expect([mtTakes('sandbox-signature'), mtTakes('live-signature'), mtTakes('sandbox-server')])->toBe([true, false, false])
        ->and([mtTakes('live-signature', sandbox: false), mtTakes('sandbox-signature', sandbox: false), mtTakes('live-server', sandbox: false)])->toBe([true, false, false]);
});

it('takes the old and the new key while one is replaced', function () {
    config(['commerce-midtrans.sandbox_signature_key' => ' new-key , old-key,']);

    expect([mtTakes('new-key'), mtTakes('old-key'), mtTakes('new-key , old-key'), mtTakes('')])->toBe([true, true, false, false]);
});

it('takes nothing without any key', function () {
    config(['commerce-midtrans.sandbox_server_key' => null]);

    expect(mtTakes(''))->toBeFalse();
});

it('compares every key in constant time, also after a match', function () {
    $verify = new ReflectionMethod(Midtrans::class, 'verify');
    $code = implode('', array_slice((array) file((string) $verify->getFileName()), $verify->getStartLine(), $verify->getEndLine() - $verify->getStartLine()));

    expect($code)->toContain("hash_equals(hash('sha512'")->toContain('|| $signed;')->not->toContain('break')->not->toContain('return');
});

it('refuses missing and non-text parts, without a warning', function (string $part, mixed $value) {
    $data = mtSigned('sandbox-server', [$part => $value]);
    Log::spy();

    expect(fn () => mtParse($data))->toThrow(InvalidWebhook::class, "{$part} is missing or not text");
    Log::shouldNotHaveReceived('warning');   // the keys have nothing to do with it
})->with(['order_id', 'status_code', 'gross_amount', 'transaction_status', 'signature_key'])->with([null, 200, true, [['x']]]);

it('logs what to look at when a signature is refused, once an hour, without keys or the message', function () {
    config(['commerce-midtrans.sandbox_signature_key' => 'sandbox-signature']);
    $logged = [];
    Log::listen(function ($entry) use (&$logged) {
        $logged[] = $entry->message.json_encode($entry->context);
    });

    foreach (range(1, 5) as $try) {
        expect(mtTakes('someone-else'))->toBeFalse();
    }
    expect($logged)->toHaveCount(1)
        ->and($logged[0])->toContain('MIDTRANS_SANDBOX_SIGNATURE_KEY')->toContain('MIDTRANS_SANDBOX_SERVER_KEY')->toContain('Access Keys')
        ->not->toContain('sandbox-signature')->not->toContain('sandbox-server')->not->toContain('A-1')->not->toContain('60000');

    mtTakes('someone-else', sandbox: false);   // the other mode has its own keys to look at
    expect($logged)->toHaveCount(2)->and($logged[1])->toContain('MIDTRANS_SIGNATURE_KEY');

    $this->travel(61)->minutes();
    mtTakes('someone-else');
    expect($logged)->toHaveCount(3);
});

it('says in the health check which key notifications are checked with, never the key', function () {
    $message = function (bool $sandbox): string {
        mtMethod($sandbox);

        return app(MidtransHealthCheck::class)->run()->message;
    };
    expect($message(true))->toBe('Sandbox. Notifications are checked with the server key.');

    config(['commerce-midtrans.sandbox_signature_key' => 'sandbox-signature']);
    expect($message(true))->toBe('Sandbox. Notifications are checked with the signature key.')
        ->and($message(false))->toBe('Live. Notifications are checked with the server key.');

    app()->detectEnvironment(fn () => 'production');
    expect($message(true))->toContain('can\'t really pay. Notifications are checked with the signature key.');

    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => false]]]);
    app()->forgetScopedInstances();
    expect(app(MidtransHealthCheck::class)->run()->message)->toBe('Configured, switched off. Notifications are checked with the signature key.');
});

it('still cancels the unused page when the server key may not expire transactions, and logs the key', function (int $code) {
    Http::fake([
        'https://api.sandbox.midtrans.com/v2/A-1/expire' => Http::response(['status_code' => (string) $code, 'status_message' => 'Refused'], $code),
        'https://app.sandbox.midtrans.com/snap/v1/transactions/tok-1/cancel' => Http::response(['canceled_at' => '2026-12-24T03:00:00Z']),
    ]);
    $method = mtMethod();
    Log::spy();

    $method->cancel((new Payment)->forceFill(['reference' => 'A-1', 'meta' => ['snap_token' => 'tok-1', 'sandbox' => true]]));

    Http::assertSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/tok-1/cancel'));
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($message, 'permissions') && $context === ['reference' => 'A-1', 'code' => $code]);
})->with([401, 403]);
