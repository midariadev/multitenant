<?php

namespace Midariadev\Multitenant\Enums;

/**
 * What a stretch of granted time came from: the free trial, a payment, or an
 * operator's activation without one — the last two earning, respectively,
 * the payment's amount and nothing.
 */
enum SubscriptionCoverageSource: string
{
    case Trial = 'trial';
    case Paid = 'paid';
    case Complimentary = 'complimentary';
}
