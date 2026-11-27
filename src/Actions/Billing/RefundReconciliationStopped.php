<?php

namespace Midariadev\Multitenant\Actions\Billing;

use RuntimeException;

/**
 * A refund reconciliation run cannot go on: the provider refused the
 * credentials or is rate limiting, the run spent its requests, or kept
 * failing. Never leaves `ReconcileBillingPaymentRefunds`.
 *
 * @internal
 */
final class RefundReconciliationStopped extends RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct("The refund reconciliation stopped: {$reason}.");
    }
}
