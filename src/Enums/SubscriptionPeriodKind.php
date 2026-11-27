<?php

namespace Midariadev\Multitenant\Enums;

/**
 * How a commercial period began: the trial a business starts with, an activation
 * a payment made, or one an operator made by hand. It is where the period
 * came from, not what paid for its days — a period opened by hand may be
 * renewed by a payment and go on, its plan unchanged. What financed each
 * stretch of time is `SubscriptionCoverage::$source`.
 */
enum SubscriptionPeriodKind: string
{
    case Trial = 'trial';
    case Paid = 'paid';
    case Complimentary = 'complimentary';
}
