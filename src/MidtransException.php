<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

use RuntimeException;

/**
 * Midtrans couldn't be reached or refused a call. The code is Midtrans'
 * status code (404: no such transaction, 0: no answer); the message never
 * holds the server key.
 */
class MidtransException extends RuntimeException
{
    /** Midtrans didn't answer, or answered with a server error: worth trying again later. */
    public function unavailable(): bool
    {
        return $this->getCode() === 0 || $this->getCode() >= 500;
    }
}
