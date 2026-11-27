<?php

namespace Midariadev\Multitenant\Database\Seeders;

use Midariadev\Multitenant\Models\Plan;
use Midariadev\Multitenant\Models\PlanEntitlement;
use Illuminate\Database\Seeder;

/**
 * Creates the plans of `config/billing.php` and what each includes, when they
 * are missing. Idempotent and never destructive: a plan or an entitlement that
 * already exists is left exactly as it is, so a price or a feature changed in
 * the database is never put back by running this again.
 */
class PlanSeeder extends Seeder
{
    public function run(): void
    {
        /** @var array<string, array{name: string, monthly_price: int, currency: string, max_users: int, ai_credits: int, ai_model_tier: string, sort_order: int, features: array<string, bool>}> $catalogue */
        $catalogue = (array) config('multitenant-billing.plans', []);

        foreach ($catalogue as $code => $definition) {
            $plan = Plan::query()->firstOrCreate(['code' => $code], [
                'name' => $definition['name'],
                'monthly_price' => $definition['monthly_price'],
                'currency' => $definition['currency'],
                'max_users' => $definition['max_users'],
                'ai_credits' => $definition['ai_credits'],
                'ai_model_tier' => $definition['ai_model_tier'],
                'sort_order' => $definition['sort_order'],
            ]);

            foreach ($definition['features'] as $feature => $enabled) {
                PlanEntitlement::query()->firstOrCreate(
                    ['plan_id' => $plan->id, 'feature' => $feature],
                    ['enabled' => $enabled],
                );
            }
        }
    }
}
