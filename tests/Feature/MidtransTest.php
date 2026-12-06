<?php

declare(strict_types=1);

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Sunrice\Commerce\Catalog\Models\Variant;
use Sunrice\Commerce\Commerce;
use Sunrice\Commerce\Features\Actions\ToggleFeature;
use Sunrice\Commerce\Orders\Models\Order;
use Sunrice\Commerce\Payments\Contracts\StartsCheckoutSession;
use Sunrice\Commerce\Payments\Events\PaymentRecorded;
use Sunrice\Commerce\Payments\Models\Payment;
use Sunrice\Commerce\Payments\Models\WebhookCall;
use Sunrice\Commerce\Payments\PaymentContext;
use Sunrice\Commerce\Payments\PaymentManager;
use Sunrice\Commerce\Pricing\CalculationState;
use Sunrice\Commerce\Settings\StoreSettings;
use Sunrice\CommerceMidtrans\Midtrans;
use Sunrice\CommerceMidtrans\MidtransClient;
use Sunrice\CommerceMidtrans\MidtransException;
use Sunrice\CommerceMidtrans\MidtransHttpClient;
use Workbench\App\Commerce\TestDeposit;

/*
 * Midtrans Snap with a fake client (no network): the redirect, its reuse,
 * signed notifications through the webhook route, and the status check.
 */

beforeEach(function () {
    $this->withoutMiddleware(ValidateCsrfToken::class);
    app(Commerce::class)->registerPaymentMethod(Midtrans::class);
    config(['honeypot.enabled' => false, 'commerce-midtrans.sandbox_server_key' => 'SB-Mid-server-test']);
    $this->mug = checkoutStore();
    app(ToggleFeature::class)->handle('midtrans', true);
    app(StoreSettings::class)->saveSection('payments', ['methods' => ['midtrans' => ['active' => true, 'title' => ['id' => 'Midtrans'], 'instructions' => ['id' => 'Bayar lewat Midtrans.']]]]);
    $this->midtrans = new class implements MidtransClient
    {
        public array $created = [];

        public array $statuses = [];

        public function installed(): bool
        {
            return true;
        }

        public function createTransaction(array $params, string $serverKey, bool $production): array
        {
            $this->created[] = [$params, $serverKey, $production];

            return ['token' => 'tok-'.count($this->created), 'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/tok-'.count($this->created)];
        }

        public function status(string $orderId, string $serverKey, bool $production): array
        {
            return $this->statuses[$orderId] ?? throw new MidtransException('Not found', 404);
        }

        public array $expired = [];

        public function expire(string $orderId, string $serverKey, bool $production): array
        {
            $this->expired[] = $orderId;

            return ['status_code' => '407', 'transaction_status' => 'expire'];
        }

        public array $refunds = [];

        public function refund(string $orderId, array $params, string $serverKey, bool $production): array
        {
            $this->refunds[] = [$orderId, $params];

            return ['status_code' => '200', 'refund_key' => $params['refund_key'], 'refund_amount' => $params['amount']];
        }

        public function cancelSnap(string $token, string $serverKey, bool $production): bool
        {
            return true;
        }
    };
    app()->instance(MidtransClient::class, $this->midtrans);
    app()->forgetScopedInstances();
});

function placeWithMidtrans(Variant $mug): Order
{
    $cart = cartWith([[$mug, 1]]);
    $input = checkoutInput(['payment_method' => 'midtrans']);
    test()->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)])
        ->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-1');
    expect(Order::query()->count())->toBe(0); // a hosted session: placed once Midtrans has a transaction

    // The shopper picks a channel on Snap (a BCA virtual account): Midtrans notifies "pending" and the order is placed.
    $reference = test()->midtrans->created[0][0]['transaction_details']['order_id'];
    $pending = ['order_id' => $reference, 'status_code' => '201', 'gross_amount' => '60000.00', 'transaction_id' => 'tx-1', 'transaction_status' => 'pending',
        'payment_type' => 'bank_transfer', 'va_numbers' => [['bank' => 'bca', 'va_number' => '12345678901']], 'currency' => 'IDR'];
    $pending['signature_key'] = hash('sha512', $reference.'201'.'60000.00'.'SB-Mid-server-test');
    // Commerce asks Midtrans before it places a hosted session's order.
    test()->midtrans->statuses[$reference] = $pending;
    test()->postJson('/commerce/webhooks/midtrans', $pending)->assertOk();
    unset(test()->midtrans->statuses[$reference]);

    return Order::query()->sole();
}

/** A notification signed with the server key, for the order's first payment unless order_id says otherwise. */
function midtransNotify(Order $order, array $data, string $key = 'SB-Mid-server-test'): TestResponse
{
    $data['order_id'] ??= $order->payments()->oldest('id')->firstOrFail()->reference;
    $data = ['status_code' => '200', 'gross_amount' => '60000.00', 'transaction_id' => 'tx-1', ...$data];
    $data['signature_key'] ??= hash('sha512', $data['order_id'].$data['status_code'].$data['gross_amount'].$key);

    return test()->postJson('/commerce/webhooks/midtrans', $data);
}

it('is offered only while its module is on and its key is set', function () {
    $offered = fn () => array_keys(app(PaymentManager::class)->available(new PaymentContext(60000)));
    expect($offered())->toContain('midtrans');

    config(['commerce-midtrans.sandbox_server_key' => null]);
    app()->forgetScopedInstances();
    expect($offered())->not->toContain('midtrans');

    config(['commerce-midtrans.sandbox_server_key' => 'SB-Mid-server-test']);
    app(ToggleFeature::class)->handle('midtrans', false);
    app()->forgetScopedInstances();
    expect($offered())->not->toContain('midtrans');
    $this->postJson('/commerce/webhooks/midtrans', [])->assertNotFound();
});

it('starts a Snap transaction once per payment and sends the customer to it', function () {
    $order = placeWithMidtrans($this->mug);
    $payment = $order->payments()->sole();
    [$params, $key, $production] = $this->midtrans->created[0];

    expect($key)->toBe('SB-Mid-server-test')->and($production)->toBeFalse()
        ->and($params['transaction_details'])->toBe(['order_id' => $payment->reference, 'gross_amount' => 60000])
        ->and($params['customer_details']['email'])->toBe('rina@example.com')
        ->and($params['callbacks']['finish'])->toEndWith("/order/{$order->order_key}/payment/return")
        ->and($params['expiry']['duration'])->toBeGreaterThan(1430)
        ->and($payment->reference)->toMatch('/^[A-Za-z0-9]+-'.$payment->id.'-[a-z0-9]{4}$/')
        ->and($payment->instructions['url'])->toBe('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-1')
        ->and($payment->meta['sandbox'])->toBeTrue();

    // The transaction is under way at Midtrans: paying again opens no second Snap page (no double charge).
    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'midtrans']);
    expect($this->midtrans->created)->toHaveCount(1);

    $this->get($order->url())->assertOk()->assertSee('Bayar lewat Midtrans.')->assertSee('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-1');
});

it('marks the payment paid on a signed settlement, once', function () {
    $order = placeWithMidtrans($this->mug);
    Event::fake([PaymentRecorded::class]);

    midtransNotify($order, ['transaction_status' => 'settlement', 'settlement_time' => '2026-10-18 10:15:00'])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total])->toBe(['processing', 'paid', 60000])
        ->and($order->payments()->sole()->paid_at->toIso8601String())->toBe('2026-10-18T03:15:00+00:00');

    midtransNotify($order, ['transaction_status' => 'settlement'])->assertOk()->assertJson(['duplicate' => true]);
    expect($order->fresh()->paid_total)->toBe(60000)
        ->and(WebhookCall::query()->orderBy('id')->pluck('status')->all())->toBe(['processed', 'processed', 'ignored']);
    Event::assertDispatchedTimes(PaymentRecorded::class, 1);
});

it('refuses a bad signature, another key and a different amount', function () {
    $order = placeWithMidtrans($this->mug);

    midtransNotify($order, ['transaction_status' => 'settlement', 'signature_key' => str_repeat('0', 128)])->assertStatus(400);
    midtransNotify($order, ['transaction_status' => 'settlement'], 'Mid-server-live')->assertStatus(400);
    // A different amount is signed, so it's answered (Midtrans stops resending) but never recorded as paid.
    midtransNotify($order, ['transaction_status' => 'settlement', 'gross_amount' => '1000.00'])->assertOk();

    expect($order->fresh()->payment_status)->toBe('unpaid')
        ->and(WebhookCall::query()->orderBy('id')->pluck('status')->all())->toBe(['processed', 'failed', 'failed', 'ignored'])
        ->and($order->events()->where('type', 'note')->pluck('message')->implode(' '))->toContain('1.000');
});

it('keeps pending and challenged payments pending', function () {
    $order = placeWithMidtrans($this->mug);

    midtransNotify($order, ['transaction_status' => 'pending', 'status_code' => '201'])->assertOk();
    midtransNotify($order, ['transaction_status' => 'capture', 'fraud_status' => 'challenge'])->assertOk();
    expect([$order->fresh()->status, $order->fresh()->payment_status])->toBe(['pending', 'unpaid']);

    midtransNotify($order, ['transaction_status' => 'capture', 'fraud_status' => 'accept'])->assertOk();
    expect($order->fresh()->payment_status)->toBe('paid');
});

it('maps denials to failed and expiry to a cancelled order', function () {
    $order = placeWithMidtrans($this->mug);
    midtransNotify($order, ['transaction_status' => 'deny', 'status_code' => '202'])->assertOk();
    expect([$order->fresh()->status, $order->fresh()->payment_status])->toBe(['failed', 'failed']);

    midtransNotify($order, ['transaction_status' => 'expire', 'status_code' => '407'])->assertOk();
    expect([$order->fresh()->status, $order->payments()->sole()->status])->toBe(['cancelled', 'expired']);
});

it('records refunds by the refunded total', function () {
    $order = placeWithMidtrans($this->mug);
    midtransNotify($order, ['transaction_status' => 'settlement'])->assertOk();

    midtransNotify($order, ['transaction_status' => 'partial_refund', 'refunds' => [['refund_chargeback_id' => 1, 'refund_amount' => '20000.00']]])->assertOk();
    expect($order->fresh()->refunded_total)->toBe(20000);
    midtransNotify($order, ['transaction_status' => 'refund', 'refunds' => [['refund_chargeback_id' => 1, 'refund_amount' => '20000.00'], ['refund_chargeback_id' => 2, 'refund_amount' => '40000.00']]])->assertOk();
    expect([$order->fresh()->refunded_total, $order->fresh()->payment_status])->toBe([60000, 'refunded']);
});

it('asks Midtrans for the status on the return and before expiring', function () {
    $order = placeWithMidtrans($this->mug);
    $reference = $order->payments()->sole()->reference;

    // Never chose a channel: Midtrans answers 404, still pending.
    $this->get("/order/{$order->order_key}/payment/return?transaction_status=settlement")->assertRedirect($order->url());
    expect($order->fresh()->payment_status)->toBe('unpaid');

    $this->midtrans->statuses[$reference] = ['order_id' => $reference, 'transaction_status' => 'settlement', 'gross_amount' => '60000.00'];
    $this->travel(25)->hours();
    $this->artisan('commerce:tick');
    expect($order->fresh()->payment_status)->toBe('paid');
});

it('charges a deposit at checkout and the balance as its own Snap transaction', function () {
    app(Commerce::class)->registerCalculationStage(TestDeposit::class, 95);
    $order = placeWithMidtrans($this->mug);
    $deposit = $order->payments()->sole();
    expect([$order->total, $order->deposit_total, $deposit->amount])->toBe([60000, 18000, 18000])
        ->and($this->midtrans->created[0][0]['transaction_details'])->toBe(['order_id' => $deposit->reference, 'gross_amount' => 18000]);

    midtransNotify($order, ['transaction_status' => 'settlement', 'gross_amount' => '18000.00'])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total, $order->balanceDue()])->toBe(['processing', 'partially_paid', 18000, 42000]);

    // The balance: a new payment and a new Midtrans order id (Midtrans refuses one twice).
    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'midtrans'])->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-2');
    $balance = $order->payments()->reorder('id', 'desc')->first();
    expect($balance->amount)->toBe(42000)->and($balance->meta['part'])->toBe('balance')->and($balance->reference)->not->toBe($deposit->reference)
        ->and($this->midtrans->created[1][0]['transaction_details'])->toBe(['order_id' => $balance->reference, 'gross_amount' => 42000]);

    // The deposit's amount on the balance's transaction isn't the balance.
    midtransNotify($order, ['order_id' => $balance->reference, 'transaction_id' => 'tx-2', 'transaction_status' => 'settlement', 'gross_amount' => '18000.00'])->assertOk();
    expect($balance->fresh()->status)->toBe('pending');
    midtransNotify($order, ['order_id' => $balance->reference, 'transaction_id' => 'tx-2', 'transaction_status' => 'settlement', 'gross_amount' => '42000.00'])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $order->paid_total])->toBe(['processing', 'paid', 60000]);
})->skip(! property_exists(CalculationState::class, 'deposit'), 'Deposits need Sunrice Commerce 0.3.');

it('keeps a deposit order open when the balance transaction expires', function () {
    app(Commerce::class)->registerCalculationStage(TestDeposit::class, 95);
    $order = placeWithMidtrans($this->mug);
    midtransNotify($order, ['transaction_status' => 'settlement', 'gross_amount' => '18000.00'])->assertOk();
    $this->post("/order/{$order->order_key}/pay", ['payment_method' => 'midtrans']);
    $balance = $order->payments()->reorder('id', 'desc')->first();

    midtransNotify($order, ['order_id' => $balance->reference, 'transaction_id' => 'tx-2', 'transaction_status' => 'expire', 'status_code' => '407', 'gross_amount' => '42000.00'])->assertOk();
    $order->refresh();
    expect([$order->status, $order->payment_status, $balance->fresh()->status])->toBe(['processing', 'partially_paid', 'expired']);
})->skip(! property_exists(CalculationState::class, 'deposit'), 'Deposits need Sunrice Commerce 0.3.');

it('shows which keys are set in its settings, never the keys', function () {
    actingAsUserWith(['commerce.settings.payments']);
    $response = $this->get('/admin/commerce/settings/payments/midtrans')->assertOk();
    $page = json_encode($response->viewData('page'));

    expect($page)->toContain('MIDTRANS_SANDBOX_SERVER_KEY (set)')->toContain('MIDTRANS_SERVER_KEY (missing)')
        ->toContain('commerce\/webhooks\/midtrans')->not->toContain('SB-Mid-server-test');

    $this->put('/admin/commerce/settings/payments/midtrans', ['values' => ['active' => true, 'sandbox' => false]])->assertRedirect('/admin/commerce/settings/payments');
    app()->forgetScopedInstances();
    expect(app(StoreSettings::class)->get('payments.methods.midtrans.sandbox'))->toBeFalse()
        ->and(array_keys(app(PaymentManager::class)->available(new PaymentContext(60000))))->not->toContain('midtrans');
});

it('distinguishes an unopened session from a pending payment and confirms cancellation', function () {
    $payment = (new Payment)->forceFill(['reference' => 'snap-order', 'meta' => ['snap_token' => 'tok-1', 'sandbox' => true]]);
    app()->instance(MidtransClient::class, $http = new class(app(MidtransHttpClient::class), $this->midtrans) extends MidtransHttpClient
    {
        public function __construct(private MidtransHttpClient $real, private MidtransClient $fake) {}

        public function status(string $orderId, string $serverKey, bool $production): array
        {
            return $this->fake->status($orderId, $serverKey, $production);
        }
    });
    $method = new Midtrans($http);
    $url = 'https://app.sandbox.midtrans.com/snap/v1/transactions/tok-1/cancel';
    Http::preventStrayRequests();
    Http::fake([$url => Http::sequence()
        ->push(['error_messages' => ['Transaction is on progress']], 400)
        ->push(['canceled_at' => '2026-11-20T10:00:00Z'])
        ->push(['error_messages' => ['token already canceled']], 400)]);

    expect($method->checkoutStatus($payment))->toBeNull();
    $this->midtrans->statuses['snap-order'] = ['order_id' => 'snap-order', 'transaction_status' => 'pending'];
    expect($method->checkoutStatus($payment)->status)->toBe('pending')
        ->and($method->cancelCheckoutSession($payment))->toBeFalse()
        ->and($method->cancelCheckoutSession($payment))->toBeTrue()
        ->and($method->cancelCheckoutSession($payment))->toBeTrue();
    Http::assertSent(fn ($request) => $request->url() === $url && $request->method() === 'POST'
        && $request->hasHeader('Authorization', 'Basic '.base64_encode('SB-Mid-server-test:')));
});

it('preserves checkout until a Midtrans payment starts on Commerce with hosted sessions', function () {
    $cart = cartWith([[$this->mug, 1]]);
    $input = checkoutInput(['payment_method' => 'midtrans']);
    $place = fn () => $this->post('/checkout', [...$input, 'action' => 'place', 'totals_hash' => seenHash($cart, $input)]);
    $place()->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-1');
    expect(Order::query()->count())->toBe(0);
    $this->get('/checkout')->assertOk()->assertSee('Jl. Sarijadi 1');

    $place()->assertRedirect('https://app.sandbox.midtrans.com/snap/v4/redirection/tok-2');
    $reference = $this->midtrans->created[1][0]['transaction_details']['order_id'];
    $this->midtrans->statuses[$reference] = ['order_id' => $reference, 'transaction_status' => 'pending'];
    $response = $this->get('/checkout');
    $order = Order::query()->sole();
    $response->assertRedirect($order->url());
    expect($order->total)->toBe(60000)->and($order->payment()->reference)->toBe($reference);
})->skip(! interface_exists(StartsCheckoutSession::class), 'Commerce does not support hosted checkout sessions');
