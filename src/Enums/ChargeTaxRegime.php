<?php

namespace Midariadev\Multitenant\Enums;

/**
 * How the taxes on what the application charges a business are treated
 * (`billing.tax.regime`): the decision accounting has to make, written down
 * so the checkout never charges without it. Not the tax regime of a business's
 * customers (`TaxRegime`).
 */
enum ChargeTaxRegime: string
{
    /** VAT is charged on top of the plan's price, at the configured rate. */
    case Vat = 'vat';

    /** Nothing is charged on top: the plan's price is the total. */
    case Excluded = 'excluded';

    /** Not decided yet: nothing can be charged. */
    case Unset = 'unset';
}
