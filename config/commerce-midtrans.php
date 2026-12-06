<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Midtrans
|--------------------------------------------------------------------------
|
| Server keys for the Midtrans method (module `midtrans`). Secrets stay in
| .env, never in the store settings. The method's "Sandbox" switch in
| Settings → Store → Payments picks the sandbox key. Without the key of
| the current mode the method is hidden at checkout.
|
*/

return [
    'server_key' => env('MIDTRANS_SERVER_KEY'),
    'sandbox_server_key' => env('MIDTRANS_SANDBOX_SERVER_KEY'),

    // Calls to Midtrans: seconds to connect and to answer, and quick retries when it doesn't answer or fails (5xx).
    'http' => [
        'connect_timeout' => (int) env('MIDTRANS_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('MIDTRANS_TIMEOUT', 15),
        'retries' => (int) env('MIDTRANS_RETRIES', 2),
        'retry_delay_ms' => 300,
    ],

    // Failover: after `threshold` failed payment pages within `window` seconds, checkout stops offering
    // Midtrans for `cooldown` seconds and shoppers get the next method (e.g. Xendit). 0 switches it off.
    'failover' => [
        'threshold' => (int) env('MIDTRANS_FAILOVER_THRESHOLD', 3),
        'window' => 300,
        'cooldown' => (int) env('MIDTRANS_FAILOVER_COOLDOWN', 300),
    ],
];
