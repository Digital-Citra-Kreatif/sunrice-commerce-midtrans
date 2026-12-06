<?php

declare(strict_types=1);

namespace Sunrice\CommerceMidtrans;

/**
 * @deprecated 0.3.0 Midtrans itself opens hosted checkout sessions now (Commerce 0.6 has them);
 *             kept so code naming this class keeps working.
 */
final class CheckoutSessionMidtrans extends Midtrans {}
