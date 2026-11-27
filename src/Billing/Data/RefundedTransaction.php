<?php

namespace Midariadev\Multitenant\Billing\Data;

use InvalidArgumentException;

/**
 * A transaction (Polar's order) as its provider reports it now, for
 * reconciling its refunds: what it says was given back so far, in minor
 * units exactly, the tax apart.
 */
final readonly class RefundedTransaction
{
    public string $currency;

    /**
     * @param  string|null  $reference  the application's reference, or null for a transaction the application did not open.
     * @param  string  $status  The provider's own status, for people reading the log.
     */
    public function __construct(
        public string $provider,
        public string $transactionId,
        public ?string $reference,
        string $currency,
        public int $refundedMinor,
        public int $refundedTaxMinor,
        public string $status,
    ) {
        if ($refundedMinor < 0 || $refundedTaxMinor < 0 || $refundedMinor > PHP_INT_MAX - $refundedTaxMinor) {
            throw new InvalidArgumentException('A refunded amount must be a non-negative whole number of minor units.');
        }

        $this->currency = Currency::normalize($currency);
    }

    /** Everything given back so far, tax included: what `metadata.refunds` holds as `amount_minor`. */
    public function totalRefundedMinor(): int
    {
        return $this->refundedMinor + $this->refundedTaxMinor;
    }
}
