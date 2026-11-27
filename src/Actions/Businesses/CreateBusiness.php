<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Businesses;

use Midariadev\Multitenant\Actions\Billing\RecordSubscriptionPeriod;
use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionStatus;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\Subscription;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Opens the workspace a user operates from: the business, their owner membership,
 * the trialing subscription and the active business pointer are created together or
 * not at all.
 */
class CreateBusiness
{
    public function __construct(private RecordSubscriptionPeriod $recordSubscriptionPeriod) {}

    public function handle(Model $user, string $name, string $timezone): Business
    {
        $business = DB::transaction(function () use ($user, $name, $timezone): Business {
            $user = $user->newQuery()->lockForUpdate()->findOrFail($user->getKey());
            $this->guardAgainstExistingBusiness($user);

            /** @var Business $business */
            $business = Business::create([
                'name' => $name,
                'timezone' => $timezone,
            ]);

            $business->members()->create([
                'user_id' => $user->getKey(),
                'role' => BusinessRole::Owner,
                'is_active' => true,
            ]);

            $subscription = $business->subscription()->create([
                'plan_id' => Plan::default()->id,
                'interval' => SubscriptionInterval::default(),
                'status' => SubscriptionStatus::Trialing,
                'starts_at' => now(),
                'trial_ends_at' => now()->addDays(Subscription::TRIAL_DAYS),
            ]);

            $this->recordSubscriptionPeriod->openTrial($subscription);

            $user->forceFill(['current_business_id' => $business->id])->save();

            return $business;
        });

        $user->refresh();

        return $business;
    }

    private function guardAgainstExistingBusiness(Model $user): void
    {
        if (! $user->isBusinessAccountActive()) {
            throw ValidationException::withMessages([
                'account' => __('This account is inactive.'),
            ]);
        }

        if ($user->currentMembership() !== null) {
            throw ValidationException::withMessages([
                'name' => __('You already belong to a business.'),
            ]);
        }
    }
}
