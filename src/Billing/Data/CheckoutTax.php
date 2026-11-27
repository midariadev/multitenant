<?php

namespace Midariadev\Multitenant\Billing\Data;

use Midariadev\Multitenant\Billing\Enums\TaxType;
use InvalidArgumentException;

/**
 * One tax the checkout's amount already includes, in whole units of its
 * currency like the amount itself. It is a breakdown of the total, never
 * something to add on top of it: the amount is what the customer pays.
 */
final readonly class CheckoutTax
{
    public function __construct(
        public TaxType $type,
        public int $amount,
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException("A checkout tax must be positive, [{$amount}] given; a tax that is not charged is left out.");
        }
    }

    /**
     * @return array{type: string, amount: int}
     */
    public function toArray(): array
    {
        return ['type' => $this->type->value, 'amount' => $this->amount];
    }
}
