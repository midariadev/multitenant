<?php

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Midariadev\Multitenant\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Stores as Expired every paid subscription whose period is over. Access
 * already stopped at `ends_at` (`Subscription::isUsable`); this is what makes
 * the status agree, so no subscription stays Active after its end.
 *
 * Each one is decided under its own row lock and checked again there: a
 * renewal that lands first moved `ends_at` forward and is left alone, and
 * running twice expires nothing twice. A trial is not touched — it expires by
 * its `trial_ends_at`, and paying is how it ends. Saved through the model so
 * the activity log records the change.
 */
class ExpireLapsedSubscriptions
{
    public function __construct(private RecordSubscriptionPeriod $recordSubscriptionPeriod) {}

    /**
     * How many subscriptions are read at a time.
     */
    private const CHUNK = 100;

    /**
     * @return int How many subscriptions were expired.
     */
    public function handle(): int
    {
        $now = CarbonImmutable::now();
        $expired = 0;

        Subscription::query()
            ->whereIn('status', $this->lapsingStatuses())
            ->where('ends_at', '<=', $now)
            ->chunkById(self::CHUNK, function ($subscriptions) use ($now, &$expired): void {
                foreach ($subscriptions as $subscription) {
                    $expired += (int) $this->expire($subscription->id, $now);
                }
            });

        return $expired;
    }

    private function expire(string $subscriptionId, CarbonImmutable $now): bool
    {
        return DB::transaction(function () use ($subscriptionId, $now): bool {
            $subscription = Subscription::query()->whereKey($subscriptionId)->lockForUpdate()->first();

            if ($subscription === null
                || ! in_array($subscription->status, $this->lapsingStatuses(), true)
                || $subscription->ends_at === null
                || $subscription->ends_at->isAfter($now)) {
                return false;
            }

            $subscription->status = SubscriptionStatus::Expired;
            $subscription->save();

            $this->recordSubscriptionPeriod->closeExpired($subscription);

            return true;
        });
    }

    /**
     * @return list<SubscriptionStatus>
     */
    private function lapsingStatuses(): array
    {
        return [SubscriptionStatus::Active, SubscriptionStatus::PastDue];
    }
}
