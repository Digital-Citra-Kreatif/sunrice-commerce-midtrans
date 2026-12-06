<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

/**
 * The calls the Midtrans method makes (bound to MidtransHttpClient, which
 * talks to Midtrans' Snap and Core APIs with timeouts and retries). Swap it
 * in the container to test without the network. Every call throws
 * MidtransException when Midtrans can't be reached or refuses; its code is
 * Midtrans' status code (404: no such transaction).
 */
interface MidtransClient
{
    /** Whether the client can be used (kept for older bindings; the HTTP client always can). */
    public function installed(): bool;

    /**
     * Snap: POST /snap/v1/transactions.
     *
     * @param  array<string, mixed>  $params
     * @return array{token: string, redirect_url: string}
     */
    public function createTransaction(array $params, string $serverKey, bool $production): array;

    /**
     * Core API: GET /v2/{order_id}/status, the same fields as a notification.
     *
     * @return array<string, mixed>
     */
    public function status(string $orderId, string $serverKey, bool $production): array;

    /**
     * Core API: POST /v2/{order_id}/expire, so a pending transaction can't be paid any more.
     *
     * @return array<string, mixed>
     */
    public function expire(string $orderId, string $serverKey, bool $production): array;

    /**
     * Core API: POST /v2/{order_id}/refund (cards, GoPay, ShopeePay, QRIS…; not bank transfers).
     *
     * @param  array{refund_key: string, amount: int, reason: string}  $params
     * @return array<string, mixed>
     */
    public function refund(string $orderId, array $params, string $serverKey, bool $production): array;

    /** Snap: POST /snap/v1/transactions/{token}/cancel. True once the Snap page can't take a payment. */
    public function cancelSnap(string $token, string $serverKey, bool $production): bool;
}
