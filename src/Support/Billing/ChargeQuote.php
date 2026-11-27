<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Support\Billing;

use Midariadev\Multitenant\Billing\Data\CheckoutTax;
use Midariadev\Multitenant\Enums\ChargeTaxRegime;

/**
 * What a plan costs a business for one month, worked out by the server
 * (`SubscriptionCharge`): the plan's price before taxes, the taxes on it and
 * the total the customer pays, all in whole units of the currency.
 *
 * `taxVersion` names the approved tax decision it was worked out under, so a
 * payment says which one it was charged by after that decision changes.
 */
final readonly class ChargeQuote
{
    /**
     * @param  list<CheckoutTax>  $taxes
     */
    public function __construct(
        public int $base,
        public array $taxes,
        public int $total,
        public string $currency,
        public ChargeTaxRegime $regime,
        public ?int $rateBasisPoints,
        public string $taxVersion,
    ) {}

    public function taxAmount(): int
    {
        return array_sum(array_map(fn (CheckoutTax $tax): int => $tax->amount, $this->taxes));
    }
}
