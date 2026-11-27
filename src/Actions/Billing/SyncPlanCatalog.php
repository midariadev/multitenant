<?php

declare(strict_types=1);

namespace Midariadev\Multitenant\Actions\Billing;

use Midariadev\Multitenant\Models\Plan;
use Illuminate\Support\Facades\DB;

/**
 * Brings the commercial values of the plans already in a database in line
 * with the catalogue (`billing.plans`). `PlanSeeder` only creates what is
 * missing, so a price or a name changed in the catalogue never reaches a
 * database that was seeded before — on purpose: the row is the source of
 * truth, and nothing rewrites it on a deploy.
 *
 * This is the deliberate step an operator takes instead. It only reports
 * unless told to write, touches only the plans the catalogue names and only
 * their name, monthly price, seats and credits, and never a code: the code is
 * what subscriptions, payments and the providers' products know a plan by.
 * Features stay as they are (`plan_features`). A payment already opened keeps
 * the amount it was opened with (`billing_payments.amount`).
 */
class SyncPlanCatalog
{
    /** The columns the catalogue decides on a plan that already exists. */
    public const COLUMNS = ['name', 'monthly_price', 'max_users', 'ai_credits'];

    /**
     * @return array{changes: list<array{plan: string, column: string, from: string|int, to: string|int}>, missing: list<string>}
     */
    public function handle(bool $write): array
    {
        /** @var array<string, array<string, mixed>> $catalogue */
        $catalogue = (array) config('multitenant-billing.plans', []);
        $changes = [];
        $missing = [];

        DB::transaction(function () use ($catalogue, $write, &$changes, &$missing): void {
            foreach ($catalogue as $code => $definition) {
                $plan = Plan::query()->where('code', $code)->lockForUpdate()->first();

                if ($plan === null) {
                    // Creating a plan is the seeder's job, with its features.
                    $missing[] = (string) $code;

                    continue;
                }

                $updates = [];

                foreach (self::COLUMNS as $column) {
                    $wanted = $definition[$column] ?? null;

                    if ($wanted === null || $plan->getAttribute($column) === $wanted) {
                        continue;
                    }

                    $changes[] = ['plan' => (string) $code, 'column' => $column, 'from' => $plan->getAttribute($column), 'to' => $wanted];
                    $updates[$column] = $wanted;
                }

                if ($write && $updates !== []) {
                    $plan->update($updates);
                }
            }
        });

        return ['changes' => $changes, 'missing' => $missing];
    }
}
