<?php

namespace Midariadev\Multitenant\Billing\Data;

use Midariadev\Multitenant\Billing\Enums\ProviderRefundStatus;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * One refund as its provider reports it: amounts in the currency's minor
 * units, exactly, with the tax given back apart from the rest.
 */
final readonly class ProviderRefund
{
    public string $currency;

    /**
     * @param  string  $transactionId  The provider's id of the transaction (the order) it gave money back of.
     * @param  string|null  $disputeId  The dispute it was made to settle or prevent, when it was.
     */
    public function __construct(
        public string $id,
        public string $transactionId,
        public ProviderRefundStatus $status,
        public int $amountMinor,
        public int $taxMinor,
        string $currency,
        public CarbonImmutable $createdAt,
        public ?CarbonImmutable $modifiedAt = null,
        public ?string $disputeId = null,
    ) {
        if (trim($id) === '' || trim($transactionId) === '') {
            throw new InvalidArgumentException('A refund needs its id and its transaction\'s.');
        }

        if ($amountMinor < 0 || $taxMinor < 0) {
            throw new InvalidArgumentException('A refund amount cannot be negative.');
        }

        $this->currency = Currency::normalize($currency);
    }

    public function succeeded(): bool
    {
        return $this->status === ProviderRefundStatus::Succeeded;
    }
}
