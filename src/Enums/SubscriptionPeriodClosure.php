<?php

namespace Midariadev\Multitenant\Enums;

/**
 * Why a subscription period stopped: its time ran out, or another period
 * took over before it did (an activation from a trial, a change of plan or of
 * kind).
 */
enum SubscriptionPeriodClosure: string
{
    case Expired = 'expired';
    case Superseded = 'superseded';
}
