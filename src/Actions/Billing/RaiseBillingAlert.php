<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Models\BillingAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writes down something billing has to tell a person, once per occurrence,
 * and has it said once the write it is about is committed.
 *
 * The row is the promise: it is inserted in whatever transaction is open —
 * `RecordBillingPaymentRefund` raises inside the one that records the refund,
 * so a refund is never committed without its alert, nor an alert without its
 * refund — and only sent after that transaction commits
 * (`DeliverBillingAlerts`). If sending fails, or the process dies first, the
 * row stays unsent and the next `billing:deliver-alerts` sends it.
 *
 * Ownership is decided by the database, never by reading first:
 * `insertOrIgnore` on the unique `idempotency_key`, and then "did my own id
 * land". Two writers raising the same occurrence — a webhook and the
 * reconciliation, two retries — leave one row, and only its writer sends it.
 * The occurrence has to come from the domain (the order and its exact amount,
 * a dispute and its status), never from the clock, or every retry is news.
 */
class RaiseBillingAlert
{
    public function __construct(private DeliverBillingAlerts $deliverBillingAlerts) {}

    /**
     * @param  string  $occurrence  What makes this the same alert as another: e.g. `refund_recorded|polar|{order}|{amount_minor}`.
     * @param  string  $summary  The log line.
     * @param  string  $message  What is reported to the error tracker, for a person.
     * @param  array<string, scalar|null>  $context  Ids and amounts only: never the customer.
     * @return string|null The alert's id when this call raised it; null when the occurrence was already raised.
     */
    public function handle(string $kind, string $occurrence, string $summary, string $message, array $context = [], ?string $provider = null, ?string $billingPaymentId = null): ?string
    {
        $id = (string) Str::ulid();
        $now = now();

        DB::table('billing_alerts')->insertOrIgnore([
            'id' => $id,
            'idempotency_key' => BillingAlert::keyFor($occurrence),
            'kind' => $kind,
            'occurrence' => Str::limit($occurrence, 497),
            'provider' => $provider,
            'billing_payment_id' => $billingPaymentId,
            'summary' => Str::limit($summary, 497),
            'message' => $message,
            'context' => json_encode($context, JSON_THROW_ON_ERROR),
            'attempts' => 0,
            'available_at' => $now,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        if (! DB::table('billing_alerts')->where('id', $id)->exists()) {
            return null;
        }

        // Right away when no transaction is open; otherwise once the one this
        // was raised in commits — and never, with nothing written, if it rolls back.
        DB::afterCommit(fn () => $this->deliverBillingAlerts->deliver($id));

        return $id;
    }
}
