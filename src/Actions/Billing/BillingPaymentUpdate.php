<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Midariadev\Multitenant\Models\BillingPayment;

/**
 * What applying a provider's report did to a payment. `transitioned` is true
 * for exactly one report per payment — the one that settled it — which is
 * what a caller keys any side effect on, so a duplicate never repeats it.
 */
final readonly class BillingPaymentUpdate
{
    public function __construct(
        public BillingPayment $payment,
        public PaymentStatus $previousStatus,
        public bool $transitioned,
    ) {}

    /**
     * This report is the one that approved the payment.
     */
    public function becameApproved(): bool
    {
        return $this->transitioned && $this->payment->status === PaymentStatus::Approved;
    }
}
