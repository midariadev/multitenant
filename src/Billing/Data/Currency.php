<?php

namespace Midariadev\Multitenant\Billing\Data;

use InvalidArgumentException;

/**
 * The one check every billing type makes on a currency: a three-letter ISO
 * 4217 code, kept in upper case. Billing code only — the data types and the
 * actions that persist payments.
 */
final class Currency
{
    public static function normalize(string $currency): string
    {
        $code = strtoupper(trim($currency));

        if (preg_match('/^[A-Z]{3}$/', $code) !== 1) {
            throw new InvalidArgumentException("[{$currency}] is not an ISO 4217 currency code.");
        }

        return $code;
    }
}
