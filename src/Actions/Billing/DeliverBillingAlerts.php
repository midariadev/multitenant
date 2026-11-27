<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingAlert;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Says what `RaiseBillingAlert` wrote down: the log line and the report to
 * the error tracker, each alert until it has been said once.
 *
 * A sender takes an alert with one conditional UPDATE — not sent, due, and
 * not held by a live sender — and only the sender whose UPDATE affected the
 * row says it. So two sweeps, or a sweep and the sender right after the
 * commit, never both send it. A sender that died while holding it lets go
 * after `billing.alerts.claim_seconds`, and the next sweep sends it.
 *
 * Delivery is at least once, not exactly once: a process that dies after
 * reporting and before marking the alert sent reports it again. The report's
 * text names the occurrence (the order and its amount, the dispute and its
 * status), so the error tracker groups the two as one, and the log line
 * carries the occurrence's key.
 *
 * Saying it failed — the log channel or the tracker threw — leaves it unsent,
 * not tried again before a growing back-off. Every failure is logged as a
 * warning (the exception's class and the attempt, never the alert's text),
 * and past `billing.alerts.critical_after_attempts` as critical; the row
 * keeps the error. `pending()` counts the alerts it failed to send, apart
 * from those another sender held, and how many have waited longer than
 * `billing.alerts.stale_after_minutes`, so the command can fail and the cron
 * monitor show it.
 */
class DeliverBillingAlerts
{
    /**
     * Send one alert if it is still to be sent and nobody else holds it.
     *
     * @return bool whether this call said it
     */
    public function deliver(string $id): bool
    {
        return $this->send($id) === true;
    }

    /**
     * @return bool|null whether this call said it, or null when it was not
     *                   this call's to say: sent, not due, or held by another sender
     */
    private function send(string $id): ?bool
    {
        if (! $this->claim($id)) {
            return null;
        }

        $alert = BillingAlert::query()->findOrFail($id);

        try {
            Log::warning($alert->summary, [
                ...($alert->context ?? []),
                'billing_alert' => $alert->id,
                'alert_kind' => $alert->kind,
                'alert_key' => $alert->idempotency_key,
            ]);

            report(new BillingException($alert->message));
        } catch (Throwable $exception) {
            $this->release($alert, $exception);

            return false;
        }

        BillingAlert::query()->whereKey($alert->id)->update([
            'sent_at' => now(),
            'claimed_at' => null,
            'last_error' => null,
        ]);

        return true;
    }

    /**
     * Send what is due and still unsent, oldest first.
     *
     * @return array{sent: int, failed: int, waiting: int, stale: int}
     */
    public function pending(?int $limit = null): array
    {
        $limit = max(1, $limit ?? (int) config('multitenant-billing.alerts.batch_size', 100));
        $sent = 0;
        $failed = 0;

        BillingAlert::query()
            ->whereNull('sent_at')
            ->where('available_at', '<=', now())
            ->orderBy('created_at')
            ->limit($limit)
            ->pluck('id')
            ->each(function (string $id) use (&$sent, &$failed): void {
                match ($this->send($id)) {
                    true => $sent++,
                    false => $failed++,
                    null => null,
                };
            });

        $unsent = BillingAlert::query()->whereNull('sent_at');

        return [
            'sent' => $sent,
            'failed' => $failed,
            'waiting' => (clone $unsent)->count(),
            'stale' => (clone $unsent)->where('created_at', '<', now()->subMinutes($this->setting('stale_after_minutes', 60)))->count(),
        ];
    }

    private function claim(string $id): bool
    {
        $now = now();

        return BillingAlert::query()
            ->whereKey($id)
            ->whereNull('sent_at')
            ->where('available_at', '<=', $now)
            ->where(fn ($query) => $query
                ->whereNull('claimed_at')
                ->orWhere('claimed_at', '<', $now->copy()->subSeconds($this->setting('claim_seconds', 300))))
            ->update([
                'claimed_at' => $now,
                'attempts' => DB::raw('attempts + 1'),
                'updated_at' => $now,
            ]) === 1;
    }

    /**
     * Let the alert go, to be tried again after a back-off that doubles with
     * every attempt, up to an hour.
     */
    private function release(BillingAlert $alert, Throwable $exception): void
    {
        $attempts = max(1, (int) BillingAlert::query()->whereKey($alert->id)->value('attempts'));
        $backoff = min(3600, 60 * (2 ** min($attempts - 1, 6)));

        BillingAlert::query()->whereKey($alert->id)->update([
            'claimed_at' => null,
            'available_at' => now()->addSeconds($backoff),
            'last_error' => mb_substr($exception::class.': '.$exception->getMessage(), 0, 1000),
            'updated_at' => now(),
        ]);

        $context = [
            'billing_alert' => $alert->id,
            'alert_kind' => $alert->kind,
            'attempts' => $attempts,
            'retry_in_seconds' => $backoff,
            'error' => $exception::class,
        ];

        try {
            if ($attempts >= $this->setting('critical_after_attempts', 5)) {
                Log::critical('A billing alert keeps failing to be sent; it is still recorded and will be tried again.', $context);
            } else {
                Log::warning('A billing alert could not be sent; it is still recorded and will be tried again.', $context);
            }
        } catch (Throwable) {
            // The channel that failed may be this one; the row still says it.
        }
    }

    private function setting(string $key, int $default): int
    {
        return max(1, (int) config("multitenant-billing.alerts.{$key}", $default));
    }
}
