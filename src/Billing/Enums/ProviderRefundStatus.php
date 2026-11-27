<?php

namespace Midariadev\Multitenant\Billing\Enums;

/**
 * Where a refund stands at its provider, in the application's words. Only a
 * succeeded refund gave money back: a pending one has not yet, and a failed
 * or cancelled one did not — or did and was reverted, which the provider
 * takes off the transaction's refunded total.
 */
enum ProviderRefundStatus: string
{
    case Pending = 'pending';

    case Succeeded = 'succeeded';

    case Failed = 'failed';

    case Canceled = 'canceled';
}
