<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * MidtransClient over Laravel's HTTP client: the server key as basic auth,
 * a connect and a total timeout, and a few quick retries when Midtrans
 * doesn't answer or answers with a server error (config
 * commerce-midtrans.http). Creating a Snap page again with the same
 * order id can't charge twice: Midtrans takes one transaction per order id.
 */
class MidtransHttpClient implements MidtransClient
{
    /** Core API status codes that are answers, not errors (407: expired). */
    protected const OK = [200, 201, 202, 407];

    public function installed(): bool
    {
        return true;
    }

    public function createTransaction(array $params, string $serverKey, bool $production): array
    {
        $json = $this->send(fn () => $this->http($serverKey)->post($this->snapUrl($production).'/snap/v1/transactions', $params), 'create a payment page');
        $token = (string) ($json['token'] ?? '');
        $url = (string) ($json['redirect_url'] ?? '');
        if ($token === '' || ! str_starts_with($url, 'https://')) {
            throw new MidtransException('Midtrans returned no payment page.', 502);
        }

        return ['token' => $token, 'redirect_url' => $url];
    }

    public function status(string $orderId, string $serverKey, bool $production): array
    {
        return $this->send(fn () => $this->http($serverKey)->get($this->coreUrl($production).'/v2/'.rawurlencode($orderId).'/status'), 'read a transaction');
    }

    public function expire(string $orderId, string $serverKey, bool $production): array
    {
        return $this->send(fn () => $this->http($serverKey)->post($this->coreUrl($production).'/v2/'.rawurlencode($orderId).'/expire'), 'expire a transaction');
    }

    public function refund(string $orderId, array $params, string $serverKey, bool $production): array
    {
        // Not retried here: refund_key makes Commerce's own retry safe, and a refund is never sent twice blindly.
        return $this->send(fn () => $this->http($serverKey, retry: false)->post($this->coreUrl($production).'/v2/'.rawurlencode($orderId).'/refund', $params), 'refund a transaction');
    }

    public function cancelSnap(string $token, string $serverKey, bool $production): bool
    {
        try {
            $response = $this->http($serverKey)->post($this->snapUrl($production).'/snap/v1/transactions/'.rawurlencode($token).'/cancel');
        } catch (ConnectionException) {
            throw new MidtransException('Midtrans could not be reached to cancel a payment page.', 0);
        }

        return ($response->successful() && filled($response->json('canceled_at')))
            || in_array('token already canceled', (array) $response->json('error_messages'), true);
    }

    /**
     * Sends the call and reads Midtrans' answer: an HTTP error or a status_code
     * outside OK becomes a MidtransException with that code.
     *
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     */
    protected function send(callable $call, string $what): array
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new MidtransException("Midtrans could not be reached to {$what}.", 0);
        }
        $json = (array) $response->json();
        $code = isset($json['status_code']) && is_numeric($json['status_code']) ? (int) $json['status_code'] : $response->status();
        if ($response->failed() || ! in_array($code, self::OK, true)) {
            $message = (string) ($json['status_message'] ?? implode(' ', array_map('strval', (array) ($json['error_messages'] ?? []))));
            throw new MidtransException("Midtrans could not {$what}: ".($message !== '' ? $message : 'HTTP '.$response->status()), $code >= 400 ? $code : $response->status());
        }

        return $json;
    }

    protected function http(string $serverKey, bool $retry = true): PendingRequest
    {
        $config = (array) config('commerce-midtrans.http', []);
        $request = Http::withBasicAuth($serverKey, '')->acceptJson()->asJson()
            ->connectTimeout((int) ($config['connect_timeout'] ?? 5))
            ->timeout((int) ($config['timeout'] ?? 15));

        if ($retry && ($tries = (int) ($config['retries'] ?? 2)) > 0) {
            $request = $request->retry($tries + 1, (int) ($config['retry_delay_ms'] ?? 300),
                fn (\Throwable $e) => $e instanceof ConnectionException || ($e instanceof RequestException && $e->response->serverError()),
                throw: false);
        }

        return $request;
    }

    protected function snapUrl(bool $production): string
    {
        return $production ? 'https://app.midtrans.com' : 'https://app.sandbox.midtrans.com';
    }

    protected function coreUrl(bool $production): string
    {
        return $production ? 'https://api.midtrans.com' : 'https://api.sandbox.midtrans.com';
    }
}
