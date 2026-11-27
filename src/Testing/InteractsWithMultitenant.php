<?php

namespace Midariadev\Multitenant\Testing;

use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;
use Midariadev\Multitenant\Actions\Businesses\CreateBusiness;
use Midariadev\Multitenant\Billing\Facades\Billing;
use Midariadev\Multitenant\Billing\Testing\FakeBillingDriver;
use Midariadev\Multitenant\Database\Seeders\PlanSeeder;
use Midariadev\Multitenant\Models\Business;

trait InteractsWithMultitenant
{
    protected function createBusinessFor(Model $user, string $name = 'Test business', string $timezone = Business::DEFAULT_TIMEZONE): Business
    {
        $this->seed(PlanSeeder::class);

        return $this->app->make(CreateBusiness::class)->handle($user, $name, $timezone);
    }

    protected function actingAsBusinessMember(Model $user): static
    {
        if ($user->currentMembership() === null) {
            throw new InvalidArgumentException('The user needs an active business membership.');
        }

        return $this->actingAs($user, config('multitenant.guard'));
    }

    protected function fakeMultitenantBilling(): FakeBillingDriver
    {
        config([
            'multitenant-billing.default' => FakeBillingDriver::PROVIDER,
            'multitenant-billing.tax.regime' => 'excluded',
            'multitenant-billing.tax.version' => 'test',
        ]);

        return Billing::fake();
    }
}
