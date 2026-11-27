<?php

namespace Midariadev\Multitenant\Enums;

enum SubscriptionInterval: string
{
    case Monthly = 'monthly';
    case Yearly = 'yearly';

    public static function default(): self
    {
        return self::Monthly;
    }

    /**
     * How many months one payment buys. Periods are counted in months with
     * `addMonthsNoOverflow`, like the AI period (`Subscription::periodAt`), so
     * a period that starts on the 31st ends on the last day of a shorter
     * month and a yearly one that starts on 29 February ends on the 28th.
     */
    public function months(): int
    {
        return match ($this) {
            self::Monthly => 1,
            self::Yearly => 12,
        };
    }
}
