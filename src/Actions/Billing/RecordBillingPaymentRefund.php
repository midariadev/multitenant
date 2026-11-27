<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Data\Currency;
use Midariadev\Multitenant\Billing\Enums\RefundRecordOutcome;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Records that a provider gave back money of one of a payment's transactions,
 * on the payment row, under `metadata.refunds.{transaction}`, and raises the
 * alert a person reads — both in one transaction, under the payment's row
 * lock, so neither is ever committed without the other.
 *
 * The approved policy keeps the business's access until its period ends, so this
 * changes nothing else: not the status (an Approved payment stays Approved —
 * the money was taken, and a final status never moves), not `paid_at` or
 * `applied_at`, not the subscription, its coverage or its period. Whatever
 * happens to the access is a person's decision. A refund made over a dispute
 * is no different.
 *
 * Keyed by the provider's transaction, so the refund of a second transaction
 * of the same attempt — a duplicate charge given back by hand — is kept
 * beside the first. Providers report the amount refunded so far, so a
 * transaction's entry is only ever replaced by a larger amount: a repeated
 * report records nothing and raises nothing (`AlreadyRecorded`). That
 * comparison is the only thing ever read back from the metadata; no access,
 * amount or status is decided from it.
 *
 * - A smaller amount than recorded never reduces the record. Said by the
 *   provider's current state (`$current`, the reconciliation reading the
 *   order now), it is a refund the provider reverted — Polar takes a refund
 *   that failed after succeeding off the order — and an alert is raised,
 *   once per reported and recorded amount (`ReportedLower`). Said by a
 *   webhook it may only be an older event delivered late, so nothing is
 *   raised (`OlderReport`): the reconciliation finds a real reversal.
 * - A report in another currency than the payment's records nothing and
 *   raises an alert, once per currency and amount (`CurrencyMismatch`).
 *
 * An entry holds the refund exactly, in the currency's minor units
 * (`amount_minor`), and in whole units (`amount`, truncated) beside it. The
 * comparison is on `amount_minor`, so a refund under one unit, or one that
 * grows within the same unit, is still recorded. An entry written before
 * `amount_minor` existed only says its whole units: it is taken to stand for
 * every amount in that unit, and is replaced only once a report says more
 * whole units — a refund that grew by less than one unit since is missed
 * rather than recorded and alerted twice.
 */
class RecordBillingPaymentRefund
{
    public function __construct(private RaiseBillingAlert $raiseBillingAlert) {}

    /**
     * @param  int  $refundedMinor  Minor units of the currency refunded so far for the transaction, exactly.
     * @param  int  $refunded  The same amount in whole units, truncated.
     * @param  string|null  $source  What reported it: the webhook event, or `reconciliation`.
     * @param  string|null  $disputeId  The provider's dispute the refund was made over, when it was.
     * @param  bool  $current  Whether the amount is the provider's state now, read from it, rather than an event that may be older.
     */
    public function handle(string $provider, string $reference, string $transactionId, int $refundedMinor, int $refunded, string $currency, ?string $source = null, ?string $disputeId = null, bool $current = false): RefundRecordOutcome
    {
        if ($refundedMinor <= 0) {
            throw new InvalidArgumentException("A refund must be positive, [{$refundedMinor}] minor units given.");
        }

        if ($refunded < 0 || $refunded > $refundedMinor) {
            throw new InvalidArgumentException("[{$refunded}] whole units cannot be the refund of [{$refundedMinor}] minor units.");
        }

        $currency = Currency::normalize($currency);

        return DB::transaction(function () use ($provider, $reference, $transactionId, $refundedMinor, $refunded, $currency, $source, $disputeId, $current): RefundRecordOutcome {
            $payment = BillingPayment::query()->where('reference', $reference)->lockForUpdate()->first();

            if ($payment === null || $payment->provider !== $provider) {
                return RefundRecordOutcome::NoSuchPayment;
            }

            $report = new RefundReport($provider, $transactionId, $refundedMinor, $refunded, $currency, $source, $disputeId);

            if (Currency::normalize($payment->currency) !== $currency) {
                $this->raiseCurrencyMismatch($payment, $report);

                return RefundRecordOutcome::CurrencyMismatch;
            }

            $metadata = $payment->metadata ?? [];
            $refunds = is_array($metadata['refunds'] ?? null) ? $metadata['refunds'] : [];
            $recorded = is_array($refunds[$transactionId] ?? null) ? $refunds[$transactionId] : [];

            if ($this->reportsLess($recorded, $refundedMinor, $refunded)) {
                if (! $current) {
                    return RefundRecordOutcome::OlderReport;
                }

                $this->raiseLower($payment, $report, $recorded);

                return RefundRecordOutcome::ReportedLower;
            }

            if ($this->alreadyRecorded($recorded, $refundedMinor, $refunded)) {
                return RefundRecordOutcome::AlreadyRecorded;
            }

            $refunds[$transactionId] = array_filter([
                'amount' => $refunded,
                'amount_minor' => $refundedMinor,
                'currency' => $currency,
                'recorded_at' => now()->toIso8601String(),
                'source' => $source,
            ], fn (mixed $value): bool => $value !== null);

            // Saved quietly: a refund is not a transition, and the model's
            // hooks have nothing to decide about it.
            $payment->metadata = [...$metadata, 'refunds' => $refunds];
            $payment->saveQuietly();

            $this->raiseRecorded($payment, $report);

            return RefundRecordOutcome::Recorded;
        });
    }

    /**
     * The provider's current state says nothing is given back of the
     * transaction (read from it now, never from an event). Nothing to record
     * — unless the application had recorded a refund of it: then every refund of it
     * was reverted, the record is kept as it was, and that is alerted once,
     * like any smaller amount (`ReportedLower`).
     */
    public function handleNothingRefunded(string $provider, string $reference, string $transactionId, string $currency, ?string $source = null): RefundRecordOutcome
    {
        $currency = Currency::normalize($currency);

        return DB::transaction(function () use ($provider, $reference, $transactionId, $currency, $source): RefundRecordOutcome {
            $payment = BillingPayment::query()->where('reference', $reference)->lockForUpdate()->first();

            if ($payment === null || $payment->provider !== $provider) {
                return RefundRecordOutcome::NoSuchPayment;
            }

            $refunds = $payment->metadata['refunds'] ?? null;
            $recorded = is_array($refunds) && is_array($refunds[$transactionId] ?? null) ? $refunds[$transactionId] : [];

            if (! $this->reportsLess($recorded, 0, 0)) {
                return RefundRecordOutcome::AlreadyRecorded;
            }

            $this->raiseLower($payment, new RefundReport($provider, $transactionId, 0, 0, $currency, $source, null), $recorded);

            return RefundRecordOutcome::ReportedLower;
        });
    }

    /**
     * Whether the entry already says at least this much was refunded: exactly
     * when it has the minor units, by whole units when it only has those.
     *
     * @param  array<mixed>  $recorded
     */
    private function alreadyRecorded(array $recorded, int $refundedMinor, int $refunded): bool
    {
        if (is_int($recorded['amount_minor'] ?? null)) {
            return $recorded['amount_minor'] >= $refundedMinor;
        }

        return is_int($recorded['amount'] ?? null) && $recorded['amount'] >= $refunded;
    }

    /**
     * Whether the report says less than the entry: exactly when it has the
     * minor units, by whole units when it only has those — an older entry
     * stands for every amount within its units.
     *
     * @param  array<mixed>  $recorded
     */
    private function reportsLess(array $recorded, int $refundedMinor, int $refunded): bool
    {
        if (is_int($recorded['amount_minor'] ?? null)) {
            return $refundedMinor < $recorded['amount_minor'];
        }

        return is_int($recorded['amount'] ?? null) && $refunded < $recorded['amount'];
    }

    private function raiseRecorded(BillingPayment $payment, RefundReport $report): void
    {
        $dispute = $report->disputeId === null ? '' : " It was given back over dispute [{$report->disputeId}]; the application does not revoke anything for it.";

        $this->raiseBillingAlert->handle(
            kind: 'refund_recorded',
            occurrence: "refund_recorded|{$report->provider}|{$report->transactionId}|{$report->refundedMinor}",
            summary: "{$report->label()} refunded an order of a billing payment; it is recorded, and the business keeps its access until its period ends.",
            message: "{$report->label()} refunded {$report->refunded} {$report->currency} ({$report->refundedMinor} in minor units) of order [{$report->transactionId}] for billing payment [{$payment->reference}]. It is recorded on the payment and the business keeps its access until its period ends; review it.{$dispute}",
            context: [
                ...$this->context($payment, $report),
                'dispute_id' => $report->disputeId,
            ],
            provider: $report->provider,
            billingPaymentId: $payment->id,
        );
    }

    /**
     * @param  array<mixed>  $recorded
     */
    private function raiseLower(BillingPayment $payment, RefundReport $report, array $recorded): void
    {
        $recordedMinor = is_int($recorded['amount_minor'] ?? null) ? $recorded['amount_minor'] : null;
        $recordedWhole = is_int($recorded['amount'] ?? null) ? $recorded['amount'] : null;
        $was = $recordedMinor !== null ? "{$recordedMinor} in minor units" : "{$recordedWhole} {$report->currency}";

        $this->raiseBillingAlert->handle(
            kind: 'refund_reported_lower',
            occurrence: "refund_reported_lower|{$report->provider}|{$report->transactionId}|{$report->refundedMinor}|".($recordedMinor ?? 'units:'.$recordedWhole),
            summary: "{$report->label()} reports less refunded on an order than the application recorded; the record was kept as it was.",
            message: "{$report->label()} now reports {$report->refundedMinor} minor units of {$report->currency} refunded of order [{$report->transactionId}] for billing payment [{$payment->reference}], less than the {$was} recorded: a refund it reverted, or a report that is wrong. Nothing was taken off the record and the business keeps its access; check the order at {$report->label()}.",
            context: [
                ...$this->context($payment, $report),
                'recorded_amount_minor' => $recordedMinor,
                'recorded_amount' => $recordedWhole,
            ],
            provider: $report->provider,
            billingPaymentId: $payment->id,
        );
    }

    private function raiseCurrencyMismatch(BillingPayment $payment, RefundReport $report): void
    {
        $this->raiseBillingAlert->handle(
            kind: 'refund_currency_mismatch',
            occurrence: "refund_currency_mismatch|{$report->provider}|{$report->transactionId}|{$report->currency}|{$report->refundedMinor}",
            summary: "{$report->label()} reported a refund in another currency than the billing payment's; nothing was recorded.",
            message: "{$report->label()} reported {$report->refundedMinor} minor units of {$report->currency} refunded of order [{$report->transactionId}] for billing payment [{$payment->reference}], which was charged in {$payment->currency}. Nothing was recorded and the business keeps its access; check the order at {$report->label()}.",
            context: [
                ...$this->context($payment, $report),
                'payment_currency' => $payment->currency,
            ],
            provider: $report->provider,
            billingPaymentId: $payment->id,
        );
    }

    /**
     * Ids and amounts only: never the customer.
     *
     * @return array<string, scalar|null>
     */
    private function context(BillingPayment $payment, RefundReport $report): array
    {
        return [
            'provider' => $report->provider,
            'payment_id' => $payment->id,
            'payment_status' => $payment->status->value,
            'reference' => $payment->reference,
            'order_id' => $report->transactionId,
            'refunded_amount' => $report->refunded,
            'refunded_amount_minor' => $report->refundedMinor,
            'currency' => $report->currency,
            'event' => $report->source,
        ];
    }
}
