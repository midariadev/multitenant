<?php

namespace Midariadev\Multitenant\Billing\Data;

use InvalidArgumentException;

/**
 * A dispute (a chargeback, or one being prevented) as its provider reports
 * it. Not a refund: whatever money a dispute gives back arrives as a refund
 * of its own, so a dispute is only ever alerted, never recorded as money.
 */
final readonly class ProviderDispute
{
    /**
     * @param  string  $status  The provider's own status, opaque to the application: each new one is news.
     */
    public function __construct(
        public string $id,
        public string $transactionId,
        public string $status,
        public ?int $amountMinor = null,
        public ?string $currency = null,
    ) {
        if (trim($id) === '' || trim($transactionId) === '' || trim($status) === '') {
            throw new InvalidArgumentException('A dispute needs its id, its transaction\'s and its status.');
        }
    }
}
