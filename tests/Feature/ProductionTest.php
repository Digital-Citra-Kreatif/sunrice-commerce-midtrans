<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Sunrice\Commerce\Features\Actions\ToggleFeature;
use Sunrice\Commerce\Orders\Actions\CancelOrderByCustomer;
use Sunrice\Commerce\Orders\Actions\RecordRefund;
use Sunrice\Commerce\Orders\Actor;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Payments\Events\PaymentAfterCancellation;
use Sunrice\Commerce\Payments\Models\WebhookCall;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Settings\StoreSettings;
use Sunrice\CommerceMidtrans\MidtransClient;
use Sunrice\CommerceMidtrans\MidtransException;
use Sunrice\CommerceMidtrans\MidtransHealthCheck;
use Sunrice\CommerceMidtrans\MidtransHttpClient;

/*
 * Midtrans against Http::fake with the payloads Midtrans documents
 * (docs.midtrans.com: Snap create, HTTP(S) notification, status, refund):
 * the real HTTP client, hosted checkout, signatures, replays, out-of-order
 * states, mismatches, refunds, closing pages, failover and the health check.
 */

const MT_KEY = 'SB-Mid-server-test-key';

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    config(['honeypot.enabled' => false, 'commerce-midtrans.sandbox_server_key' => MT_KEY, 'commerce-midtrans.http.retries' => 0,
        'app.timezone' => 'UTC', 'commerce.timezone' => 'Asia/Jakarta']);
    $this->mug = checkoutStore();
    app(ToggleFeature::class)->handle('midtrans', true);
    app(StoreSettings::class)->saveSection('payments', ['order' => ['midtrans', 'bank_transfer'], 'methods' => [
        'midtrans' => ['active' => true, 'title' => ['id' => 'Midtrans', 'en' => 'Midtrans'], 'deadline_hours' => 24],
        'bank_transfer' => ['active' => true, 'title' => ['id' => 'Transfer bank', 'en' => 'Bank transfer'], 'unique_code' => 'add', 'unique_min' => 1, 'unique_max' => 999,
            'accounts' => [['bank' => 'bca', 'number' => '1234567890', 'holder' => 'Toko Mug']]],
    ]]);
    app()->forgetInstance(MidtransClient::class);
    app()->forgetScopedInstances();
    $this->state = null;   // what Midtrans' status API answers (null: 404)
    Http::preventStrayRequests();
    Http::fake([
        'https://app.sandbox.midtrans.com/snap/v1/transactions' => fn (HttpRequest $r) => isset($this->snap) ? ($this->snap)($r) : Http::response(mtFixture('snap-create'), 201),
        'https://app.sandbox.midtrans.com/snap/v1/transactions/*/cancel' => Http::response(['canceled_at' => '2026-12-06T03:00:00Z']),
        'https://api.sandbox.midtrans.com/v2/*/status' => fn (HttpRequest $r) => str_contains($r->url(), '/v2/down/') ? Http::failedConnection()
            : Http::response($this->state ?? mtFixture('status-not-found')),
        'https://api.sandbox.midtrans.com/v2/*/expire' => Http::response(['status_code' => '407', 'transaction_status' => 'expire']),
        'https://api.sandbox.midtrans.com/v2/*/refund' => fn (HttpRequest $r) => Http::response([...mtFixture('refund-success'), 'refund_key' => $r['refund_key'], 'refund_amount' => $r['amount'].'.00']),
    ]);
});

/** @return array<string, mixed> a documented Midtrans payload */
function mtFixture(string $name): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/midtrans/'.$name.'.json'), true);
}

/** A documented notification for this reference, signed with the key (Midtrans' own signature rule). */
function mtNotification(string $fixture, string $reference, array $overrides = [], string $key = MT_KEY): array
{
    $data = [...mtFixture($fixture), 'order_id' => $reference, ...$overrides];
    $data['signature_key'] = hash('sha512', $data['order_id'].$data['status_code'].$data['gross_amount'].$key);

    return $data;
}

function mtPost(array $data): TestResponse
{
    return test()->postJson('/commerce/webhooks/midtrans', $data);
}

/** Checkout with Midtrans: the Snap page opens, the shopper picks a BCA virtual account, Midtrans notifies pending. */
function mtPlace(): Order
{
    $cart = cartWith([[test()->mug, 1]]);
    $input = checkoutInput(['payment_method' => 'midtrans']);
    test()->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])
        ->assertRedirect(mtFixture('snap-create')['redirect_url']);
    $reference = (string) collect(Http::recorded())->map(fn ($pair) => $pair[0])
        ->first(fn (HttpRequest $r) => str_ends_with($r->url(), '/snap/v1/transactions'))['transaction_details']['order_id'];
    test()->state = mtNotification('notification-bank-transfer-pending', $reference);
    mtPost(test()->state)->assertOk();

    return Order::query()->sole();
}

it('opens Snap with basic auth, whole rupiah, the WIB expiry and the return URL; never the key in the body', function () {
    $order = mtPlace();
    $payment = $order->payments()->sole();

    Http::assertSent(function (HttpRequest $r) use ($order, $payment) {
        if ($r->url() !== 'https://app.sandbox.midtrans.com/snap/v1/transactions') {
            return false;
        }

        return $r->hasHeader('Authorization', 'Basic '.base64_encode(MT_KEY.':'))
            && $r['transaction_details'] === ['order_id' => $payment->reference, 'gross_amount' => 60000]
            && str_ends_with((string) $r['expiry']['start_time'], '+0700') && $r['expiry']['unit'] === 'minute'
            && str_ends_with((string) $r['callbacks']['finish'], "/order/{$order->order_key}/payment/return")
            && ! str_contains($r->body(), MT_KEY);
    });
    expect([$order->status, $order->payment_status, $order->total])->toBe(['pending', 'unpaid', 60000])
        ->and($order->adjustments()->where('source_type', 'unique_code')->exists())->toBeFalse();   // gateway amounts get no transfer code
});

it('records a documented settlement once, keeps paid against replays and late pending or expire notifications', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;
    $settlement = mtNotification('notification-bank-transfer-settlement', $reference);

    mtPost($settlement)->assertOk();
    mtPost($settlement)->assertOk()->assertJson(['duplicate' => true]);
    // Out of order: a delayed "pending" and a later "expire" can't undo the payment.
    mtPost(mtNotification('notification-bank-transfer-pending', $reference, ['transaction_id' => '9aed5972-5b6a-401e-894b-a32c91ed1a3a']))->assertOk();
    mtPost(mtNotification('notification-bank-transfer-expire', $reference))->assertOk();

    $order->refresh();
    $payment = $order->payments()->sole();
    expect([$order->status, $order->payment_status, $order->paid_total, $payment->status])->toBe(['processing', 'paid', 60000, 'paid'])
        ->and($payment->paid_at->toIso8601String())->toBe('2026-12-06T03:05:00+00:00')   // 10:05 WIB
        ->and($payment->meta['last_result'])->not->toHaveKey('signature_key');
});

it('records a payment that settles after the order expired, without reopening it, and tells staff', function () {
    Event::fake([PaymentAfterCancellation::class]);
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;

    mtPost(mtNotification('notification-bank-transfer-expire', $reference))->assertOk();
    expect([$order->fresh()->status, $order->fresh()->payment_status])->toBe(['cancelled', 'unpaid']);

    mtPost(mtNotification('notification-bank-transfer-settlement', $reference))->assertOk();
    expect([$order->fresh()->status, $order->payments()->sole()->status])->toBe(['cancelled', 'paid']);
    Event::assertDispatched(PaymentAfterCancellation::class);
});

it('refuses notifications signed with another key or for a payment made in the other mode', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;

    mtPost(mtNotification('notification-bank-transfer-settlement', $reference, [], 'Mid-server-someone-else'))->assertStatus(400);
    mtPost([...mtNotification('notification-bank-transfer-settlement', $reference), 'gross_amount' => '1.00'])->assertStatus(400);   // tampered after signing

    // The store went live: a live-signed notification for the sandbox payment is refused, not recorded.
    config(['commerce-midtrans.server_key' => 'Mid-server-live']);
    app(StoreSettings::class)->saveSection('payments', ['methods' => [...(array) app(StoreSettings::class)->get('payments.methods'), 'midtrans' => ['active' => true, 'sandbox' => false, 'title' => ['id' => 'Midtrans']]]]);
    app()->forgetScopedInstances();
    mtPost(mtNotification('notification-bank-transfer-settlement', $reference, [], 'Mid-server-live'))->assertStatus(400);

    expect($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WebhookCall::query()->where('status', 'failed')->pluck('error')->last())->toContain('sandbox');
});

it('never records a different amount or currency as paid, notes it once and stops Midtrans resending', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;

    mtPost(mtNotification('notification-bank-transfer-settlement', $reference, ['gross_amount' => '59000.00']))->assertOk();   // underpaid
    mtPost(mtNotification('notification-bank-transfer-settlement', $reference, ['gross_amount' => '70000.00', 'transaction_id' => 'tx-over']))->assertOk();   // overpaid
    mtPost(mtNotification('notification-bank-transfer-settlement', $reference, ['currency' => 'USD', 'transaction_id' => 'tx-usd']))->assertOk();

    $notes = $order->events()->where('type', 'note')->pluck('message')->implode(' | ');
    expect($order->fresh()->payment_status)->toBe('unpaid')->and($order->payments()->sole()->status)->toBe('pending')
        ->and($notes)->toContain('59.000')->toContain('70.000');
});

it('expires the Midtrans transaction when the shopper cancels, so the old page takes no money', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;
    app(CancelOrderByCustomer::class)->handle($order->fresh(), 'Changed my mind');

    expect($order->fresh()->status)->toBe('cancelled')->and($order->payments()->sole()->status)->toBe('cancelled');
    Http::assertSent(fn (HttpRequest $r) => $r->method() === 'POST' && $r->url() === "https://api.sandbox.midtrans.com/v2/{$reference}/expire");
});

it('refunds GoPay through Midtrans once, with an idempotent refund key, and ignores its own refund notification', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;
    mtPost(mtNotification('notification-gopay-settlement', $reference))->assertOk();

    app(RecordRefund::class)->handle($order->fresh(), 20000, [], 'Returned item', false, Actor::system(), viaGateway: true);

    $sent = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn (HttpRequest $r) => str_ends_with($r->url(), '/refund'))->values();
    expect($sent)->toHaveCount(1)->and($sent[0]['amount'])->toBe(20000)->and($sent[0]['refund_key'])->toStartWith('sr')
        ->and($order->fresh()->refunded_total)->toBe(20000);

    // Midtrans then notifies the refund it made: already counted.
    mtPost(mtNotification('notification-gopay-refund', $reference, ['refunds' => [[...mtFixture('notification-gopay-refund')['refunds'][0], 'refund_key' => $sent[0]['refund_key']]]]))->assertOk();
    expect($order->fresh()->refunded_total)->toBe(20000);
});

it('records a refund made in the Midtrans dashboard', function () {
    $order = mtPlace();
    $reference = $order->payments()->sole()->reference;
    mtPost(mtNotification('notification-gopay-settlement', $reference))->assertOk();

    mtPost(mtNotification('notification-gopay-refund', $reference))->assertOk();
    expect([$order->fresh()->refunded_total, $order->fresh()->payment_status])->toBe([20000, 'partially_refunded']);
});

it('says a bank transfer can\'t be refunded by Midtrans and leaves the money untouched', function () {
    $order = mtPlace();
    mtPost(mtNotification('notification-bank-transfer-settlement', $order->payments()->sole()->reference))->assertOk();

    expect(fn () => app(RecordRefund::class)->handle($order->fresh(), 10000, [], 'Damaged', false, Actor::system(), viaGateway: true))
        ->toThrow(ValidationException::class, 'Midtrans tidak bisa mengembalikan dana pembayaran bank transfer');

    expect($order->fresh()->refunded_total)->toBe(0);
    Http::assertNotSent(fn (HttpRequest $r) => str_ends_with($r->url(), '/refund'));
});

it('retries a Snap call Midtrans fails with a server error', function () {
    config(['commerce-midtrans.http.retries' => 2, 'commerce-midtrans.http.retry_delay_ms' => 1]);
    $this->snap = Http::sequence()
        ->push(['error_messages' => ['Internal error']], 500)
        ->push(['error_messages' => ['Internal error']], 503)
        ->push(mtFixture('snap-create'), 201);

    $snap = app(MidtransHttpClient::class)->createTransaction(['transaction_details' => ['order_id' => 'A-1', 'gross_amount' => 1000]], MT_KEY, false);

    expect($snap['token'])->toBe(mtFixture('snap-create')['token']);
});

it('turns Midtrans errors and timeouts into exceptions without the key', function () {
    $this->snap = fn () => Http::response(['error_messages' => ['Access denied due to unauthorized transaction, please check client or server key']], 401);
    $client = app(MidtransHttpClient::class);

    expect(fn () => $client->status('missing', MT_KEY, false))->toThrow(fn (MidtransException $e) => expect($e->getCode())->toBe(404))
        ->and(fn () => $client->status('down', MT_KEY, false))->toThrow(fn (MidtransException $e) => expect([$e->getCode(), $e->unavailable()])->toBe([0, true]))
        ->and(fn () => $client->createTransaction([], MT_KEY, false))->toThrow(fn (MidtransException $e) => expect($e->getMessage())->toContain('unauthorized')->not->toContain(MT_KEY));
});

it('fails over: while Snap keeps failing checkout offers the next method and says so, then Midtrans comes back', function () {
    $this->snap = fn () => Http::response(['error_messages' => ['Service unavailable']], 503);
    Log::spy();
    $offered = function (): array {
        app()->forgetScopedInstances();

        return array_keys(app(PaymentManager::class)->available(new PaymentContext(60000)));
    };
    expect($offered())->toBe(['midtrans', 'bank_transfer']);

    // Retry the same checkout so a new guest cart cannot merge into the buyer's cart.
    $cart = cartWith([[$this->mug, 1]]);
    $input = checkoutInput(['payment_method' => 'midtrans']);
    foreach (range(1, 3) as $try) {
        $this->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])
            ->assertRedirect('/checkout')->assertSessionHas('commerce.error');
    }
    if (trans()->has('commerce::checkout.errors.payment_unavailable')) {   // the shopper's message (Commerce ≥ 0.6.58)
        expect(session('commerce.error'))->toContain('Midtrans')->toContain('belum ditagih');
    }

    expect($offered())->toBe(['bank_transfer'])
        ->and(Order::query()->where('type', 'order')->count())->toBe(0)
        ->and(app(MidtransHealthCheck::class)->run()->status)->toBe('warning')
        ->and(app(PaymentManager::class)->get('midtrans')->statusLine())->toStartWith('Midtrans beberapa kali gagal, jadi checkout menawarkan metode pembayaran lain sampai ');
    Log::shouldHaveReceived('warning')->withArgs(fn ($message, $context = []) => ! str_contains($message.json_encode($context), MT_KEY));

    $this->travel(6)->minutes();
    expect($offered())->toBe(['midtrans', 'bank_transfer']);
});

it('reports "Not configured" until the key is set, and warns when switched on without one', function () {
    config(['commerce-midtrans.sandbox_server_key' => null]);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => false, 'title' => ['id' => 'Midtrans']]]]);
    app()->forgetScopedInstances();
    expect(app(MidtransHealthCheck::class)->run())->toMatchObject(['status' => 'ok', 'message' => 'Not configured.']);

    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => true, 'title' => ['id' => 'Midtrans']]]]);
    app()->forgetScopedInstances();
    expect(app(MidtransHealthCheck::class)->run())->toMatchObject(['status' => 'warning'])
        ->and(array_keys(app(PaymentManager::class)->available(new PaymentContext(60000))))->not->toContain('midtrans');
});

it('says on the form whether Midtrans is connected, in the panel\'s language and without server variables, keys or the webhook address', function (string $locale, bool $sandbox, ?string $test, ?string $live, string $says) {
    config(['commerce-midtrans.sandbox_server_key' => $test, 'commerce-midtrans.server_key' => $live, 'sunrice-admin.locale' => $locale]);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => true, 'sandbox' => $sandbox]]]);
    app()->forgetScopedInstances();
    actingAsUserWith(['commerce.settings.payments']);

    $form = $this->get('/admin/commerce/settings/payments/midtrans')->assertOk()->viewData('page')['props']['form'];
    $help = collect($form['fields'])->firstWhere('handle', 'sandbox')['instructions'];
    $switch = $locale === 'id' ? 'Aktif: pembayaran hanya uji coba dan tidak ada uang yang ditagih. Nonaktif: pelanggan membayar dengan uang sungguhan.'
        : 'On: payments are only tests and no money is charged. Off: customers pay real money.';

    expect($help)->toBe("{$says} {$switch}")
        ->and(json_encode($form))->not->toContain('MIDTRANS_', '.env', 'webhooks', 'key-of-');
})->with([
    'nothing set' => ['en', true, null, null, 'Midtrans isn\'t connected in test mode yet, so checkout doesn\'t offer it. Ask your developer to add the Midtrans test keys.'],
    'test only' => ['en', true, 'key-of-test', null, 'Midtrans is connected in test mode. Real payments aren\'t connected yet: ask your developer to add the live Midtrans keys before you switch this off.'],
    'both, in test mode' => ['en', true, 'key-of-test', 'key-of-live', 'Midtrans is connected in test mode.'],
    'live without its keys' => ['en', false, 'key-of-test', null, 'Midtrans isn\'t connected for real payments yet, so checkout doesn\'t offer it. Ask your developer to add the live Midtrans keys.'],
    'live' => ['en', false, null, 'key-of-live', 'Midtrans is connected for real payments.'],
    'nothing set, Indonesian' => ['id', true, null, null, 'Midtrans belum terhubung dalam mode uji, jadi belum muncul di checkout. Minta developer Anda memasang kunci uji Midtrans.'],
    'test only, Indonesian' => ['id', true, 'key-of-test', null, 'Midtrans sudah terhubung dalam mode uji. Pembayaran sungguhan belum terhubung: minta developer Anda memasang kunci live Midtrans sebelum mode ini dinonaktifkan.'],
    'live, Indonesian' => ['id', false, null, 'key-of-live', 'Midtrans sudah terhubung untuk pembayaran sungguhan.'],
]);

it('describes itself in Features in the panel\'s language, without server variables', function () {
    config(['sunrice-admin.locale' => 'id']);
    actingAsUserWith(['commerce.settings.features']);

    $groups = $this->get('/admin/commerce/settings/features')->assertOk()->viewData('page')['props']['groups'];

    expect(collect($groups)->pluck('features')->flatten(1)->firstWhere('key', 'midtrans')['description'])
        ->toBe('Pelanggan membayar dengan kartu, e-wallet, QRIS, atau virtual account di halaman pembayaran Midtrans. Butuh akun Midtrans.');
});

it('shows the sandbox switch on for a method never saved, as it runs', function () {
    app(StoreSettings::class)->saveSection('payments', ['methods' => []]);
    app()->forgetScopedInstances();
    actingAsUserWith(['commerce.settings.payments']);

    $values = $this->get('/admin/commerce/settings/payments/midtrans')->assertOk()->viewData('page')['props']['form']['values'];

    expect($values['sandbox'])->toBeTrue()->and(app(PaymentManager::class)->get('midtrans')->sandbox())->toBeTrue();
});
