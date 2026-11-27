<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\ActivateSubscription;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Support\Billing\BusinessSeats;
use Illuminate\Console\Command;

/**
 * Activates a business's subscription by hand, for a business that paid outside the
 * checkout. The activation itself is `ActivateSubscription`, the same one a
 * confirmed payment runs, so each run buys one period: from now for a business
 * that is not paid up, added to the end of the current one for a business that is.
 */
class ActivateSubscriptionCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:activate-subscription {business : Business id or exact name} {plan} {interval}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Activate the subscription of a business that paid outside the checkout, for one period';

    /**
     * Execute the console command.
     */
    public function handle(ActivateSubscription $activate, BusinessSeats $seats): int
    {
        $business = $this->resolveBusiness($this->argument('business'));

        if ($business === null) {
            $this->error('No business matches ['.$this->argument('business').'].');

            return self::FAILURE;
        }

        // A plan code, or a name plans had before they were rows (solo, team).
        $plan = Plan::byCode((string) $this->argument('plan'));
        $interval = SubscriptionInterval::tryFrom((string) $this->argument('interval'));

        if ($plan === null) {
            $this->error('Unknown plan. Use one of: '.Plan::query()->orderBy('sort_order')->pluck('code')->implode(', '));

            return self::FAILURE;
        }

        if ($interval === null) {
            $this->error('Unknown interval. Use one of: '.$this->values(SubscriptionInterval::cases()));

            return self::FAILURE;
        }

        $subscription = $activate->handle($business, $plan, $interval);

        $this->info(sprintf(
            'Activated %s on the %s plan, billed %s, paid until %s.',
            $business->name,
            $plan->code,
            $subscription->interval->value,
            $subscription->ends_at?->toIso8601String(),
        ));

        // Nobody is retired for a smaller plan; the business only stops taking
        // people in until it is within it (`BusinessSeats`).
        $usage = $seats->usage($business);

        if ($usage['limit'] !== null && $usage['active'] > $usage['limit']) {
            $this->warn(sprintf(
                '%s has %d active members and the %s plan includes %d: they all keep working, and nobody else can join until the business is within the plan.',
                $business->name,
                $usage['active'],
                $plan->code,
                $usage['limit'],
            ));
        }

        return self::SUCCESS;
    }

    /**
     * The business argument takes an id or an exact name, whichever the operator
     * has at hand.
     */
    private function resolveBusiness(string $business): ?Business
    {
        return Business::query()->find($business)
            ?? Business::query()->where('name', $business)->first();
    }

    /**
     * @param  array<int, SubscriptionInterval>  $cases
     */
    private function values(array $cases): string
    {
        return implode(', ', array_map(fn ($case): string => $case->value, $cases));
    }
}
