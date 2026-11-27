<?php

namespace Midariadev\Multitenant\Billing\Enums;

/**
 * Where a payment stands, in the application's words. Every driver translates its
 * provider's states into these; no provider's vocabulary goes past it.
 */
enum PaymentStatus: string
{
    /** Started and not settled yet: the customer or the provider still has to act. */
    case Pending = 'pending';

    /** The money was taken. */
    case Approved = 'approved';

    /** The provider or the customer's bank refused it. */
    case Declined = 'declined';

    /** Abandoned or voided before it settled. */
    case Cancelled = 'cancelled';

    /** It broke on the way: a provider error, not a refusal. */
    case Failed = 'failed';

    /**
     * Whether the payment can no longer change on its own.
     */
    public function isFinal(): bool
    {
        return $this !== self::Pending;
    }

    /**
     * Whether a report of `$status` may move a payment that is in this one.
     * Only a pending payment moves, and only to a different status: a final
     * one never goes back, so a duplicated or late report cannot undo it.
     */
    public function canTransitionTo(self $status): bool
    {
        return ! $this->isFinal() && $status !== $this;
    }
}
