<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Illuminate\Support\Str;

/**
 * What one refund reconciliation run found and did for one provider: counts,
 * and — for a dry run or a single order — one line per order looked at, with
 * ids and amounts only, nothing about the customer.
 */
final class RefundReconciliationReport
{
    /** Identifies this run in every log line it writes. */
    public readonly string $run;

    public function __construct(public readonly string $provider, public readonly bool $dryRun = false, ?string $run = null)
    {
        $this->run = $run ?? (string) Str::ulid();
    }

    /** Requests made to the provider. */
    public int $requests = 0;

    /** Refunds read from the provider's list, inside the window. */
    public int $refundsListed = 0;

    /** Whether the whole window was read: up to a refund older than it, or the end of the list. */
    public bool $windowComplete = false;

    public int $disputesListed = 0;

    /** Whether every page of disputes was read. */
    public bool $disputesComplete = false;

    /** Orders whose refunds were compared with the application's record. */
    public int $checked = 0;

    /** Of those, read again by the daily sweep rather than found in the window. */
    public int $swept = 0;

    /** Already as the application recorded it: nothing written. */
    public int $inSync = 0;

    /** More refunded than recorded: recorded now, with its alert. */
    public int $recorded = 0;

    /** Less refunded than recorded: kept as recorded, alerted. */
    public int $reportedLower = 0;

    /** In another currency than the payment's: nothing recorded, alerted. */
    public int $currencyMismatches = 0;

    /** The order and its refunds do not add up: nothing recorded, alerted. */
    public int $inconsistent = 0;

    /** Orders of no payment of the application with this provider: another environment's. */
    public int $foreign = 0;

    /** Orders of a payment that is not Approved: left to `billing:reconcile-pending`. */
    public int $notApproved = 0;

    /** Disputes alerted for the first time in their current status. */
    public int $disputesAlerted = 0;

    /** Orders the provider could not be asked about, or answered unusably. */
    public int $unreadable = 0;

    /** Requests that failed. */
    public int $errors = 0;

    /** Why the run stopped early: `unauthorized`, `rate_limited`, `requests` (budget spent) or `errors`. */
    public ?string $stopped = null;

    /** How long the provider said to wait, when it rate limited the run. */
    public ?int $retryAfter = null;

    /**
     * One line per order looked at, for a dry run or a single order.
     *
     * @var list<array<string, scalar|null>>
     */
    public array $lines = [];

    /**
     * Whether this run left something unread or unresolved: the next runs
     * read it again, and a streak of them is reported.
     */
    public function isIncomplete(): bool
    {
        return $this->stopped !== null || $this->errors > 0 || ! $this->windowComplete || ! $this->disputesComplete;
    }

    /**
     * Whether something failed in this run — a request the provider refused,
     * rate limited, timed out or answered unusably, or an order that could not
     * be read — rather than only running out of its request budget. The
     * command exits with an error for it, so the scheduler's failure hook and
     * the cron monitor see it.
     */
    public function hasFailed(): bool
    {
        return $this->errors > 0 || $this->unreadable > 0 || in_array($this->stopped, ['unauthorized', 'rate_limited', 'errors'], true);
    }

    /**
     * @return array<string, int|string|bool|null>
     */
    public function toArray(): array
    {
        return [
            'provider' => $this->provider,
            'dry_run' => $this->dryRun,
            'requests' => $this->requests,
            'refunds_listed' => $this->refundsListed,
            'window_complete' => $this->windowComplete,
            'disputes_listed' => $this->disputesListed,
            'disputes_complete' => $this->disputesComplete,
            'checked' => $this->checked,
            'swept' => $this->swept,
            'in_sync' => $this->inSync,
            'recorded' => $this->recorded,
            'reported_lower' => $this->reportedLower,
            'currency_mismatches' => $this->currencyMismatches,
            'inconsistent' => $this->inconsistent,
            'foreign' => $this->foreign,
            'not_approved' => $this->notApproved,
            'disputes_alerted' => $this->disputesAlerted,
            'unreadable' => $this->unreadable,
            'errors' => $this->errors,
            'stopped' => $this->stopped,
            'retry_after' => $this->retryAfter,
        ];
    }
}
