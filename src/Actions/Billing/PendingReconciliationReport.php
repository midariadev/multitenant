<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Enums\PaymentStatus;
use Illuminate\Support\Str;

/**
 * What one reconciliation run found and did, in counts only — no reference,
 * no provider id, nothing a log line should not carry.
 */
final class PendingReconciliationReport
{
    /** Identifies this run in every log line it writes. */
    public readonly string $run;

    public function __construct(?string $run = null)
    {
        $this->run = $run ?? (string) Str::ulid();
    }

    /** Pending payments old enough to ask about, by provider id or by reference. */
    public int $found = 0;

    /** Of those, the ones the provider was actually asked about (bounded by the run's limit). */
    public int $queried = 0;

    /** The provider reported a different status, and it was applied. */
    public int $changed = 0;

    public int $approved = 0;

    public int $declined = 0;

    public int $cancelled = 0;

    public int $failed = 0;

    /** The provider still says Pending, or the payment settled meanwhile. */
    public int $unchanged = 0;

    /** Asking or applying failed for this payment; the run went on. */
    public int $errors = 0;

    /** Of `found`, those whose provider id never arrived: they are searched for by reference. */
    public int $withoutProviderPaymentId = 0;

    /** Searched for by reference, and the provider had it: settled like any other answer. */
    public int $foundByReference = 0;

    /** Searched for by reference, and the provider has no such payment: left Pending. */
    public int $notFoundByReference = 0;

    /** Without a provider id and past the window for searching by reference: not asked about. */
    public int $tooOldToSearch = 0;

    public function recordTransition(PaymentStatus $status): void
    {
        $this->changed++;

        match ($status) {
            PaymentStatus::Approved => $this->approved++,
            PaymentStatus::Declined => $this->declined++,
            PaymentStatus::Cancelled => $this->cancelled++,
            PaymentStatus::Failed => $this->failed++,
            PaymentStatus::Pending => null,
        };
    }

    /**
     * @return array<string, int>
     */
    public function toArray(): array
    {
        return [
            'found' => $this->found,
            'queried' => $this->queried,
            'changed' => $this->changed,
            'approved' => $this->approved,
            'declined' => $this->declined,
            'cancelled' => $this->cancelled,
            'failed' => $this->failed,
            'unchanged' => $this->unchanged,
            'errors' => $this->errors,
            'without_provider_payment_id' => $this->withoutProviderPaymentId,
            'found_by_reference' => $this->foundByReference,
            'not_found_by_reference' => $this->notFoundByReference,
            'too_old_to_search' => $this->tooOldToSearch,
        ];
    }
}
