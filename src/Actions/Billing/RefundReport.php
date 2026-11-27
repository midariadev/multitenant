<?php

namespace Midariadev\Multitenant\Actions\Billing;

/**
 * One provider's report of what a transaction gave back so far, as
 * `RecordBillingPaymentRefund` was handed it.
 *
 * @internal
 */
final readonly class RefundReport
{
    public function __construct(
        public string $provider,
        public string $transactionId,
        public int $refundedMinor,
        public int $refunded,
        public string $currency,
        public ?string $source,
        public ?string $disputeId,
    ) {}

    /** The provider as a person reads it: `polar` is "Polar". */
    public function label(): string
    {
        return ucfirst($this->provider);
    }
}
