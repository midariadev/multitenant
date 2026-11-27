<?php

namespace Midariadev\Multitenant\Billing\Enums;

/**
 * A tax a checkout's total already includes, as a driver is told about it.
 * Each driver maps it to its provider's name for it, or refuses it.
 */
enum TaxType: string
{
    /** Value added tax (IVA). */
    case Vat = 'vat';
}
