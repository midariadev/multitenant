<?php

namespace Midariadev\Multitenant\Billing\Enums;

/**
 * What `RecordBillingPaymentRefund` did with a provider's report of how much
 * of a transaction was given back so far.
 */
enum RefundRecordOutcome: string
{
    /** More than was recorded: recorded, and its alert raised in the same transaction. */
    case Recorded = 'recorded';

    /** Exactly what was recorded, or covered by an older entry: nothing written, nothing raised. */
    case AlreadyRecorded = 'already_recorded';

    /**
     * Less than was recorded: a refund the provider reverted. Nothing is ever
     * taken off the record; an alert is raised, once per amount.
     */
    case ReportedLower = 'reported_lower';

    /**
     * Less than was recorded, in an event that may be older than the record
     * (a webhook delivered late): nothing written, nothing raised. Only the
     * provider's current state is alerted on (`ReportedLower`).
     */
    case OlderReport = 'older_report';

    /** In another currency than the payment's: nothing recorded, an alert raised. */
    case CurrencyMismatch = 'currency_mismatch';

    /** No payment of that provider has the reference: another environment's, nothing to do. */
    case NoSuchPayment = 'no_such_payment';
}
