<?php

namespace Midariadev\Multitenant;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Routing\Router;
use Illuminate\Support\ServiceProvider;
use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Console\Commands\ActivateSubscriptionCommand;
use Midariadev\Multitenant\Console\Commands\CheckBillingPaymentCommand;
use Midariadev\Multitenant\Console\Commands\DeliverBillingAlertsCommand;
use Midariadev\Multitenant\Console\Commands\ExpireLapsedSubscriptionsCommand;
use Midariadev\Multitenant\Console\Commands\ReconcileBillingPaymentRefundsCommand;
use Midariadev\Multitenant\Console\Commands\ReconcilePendingBillingPaymentsCommand;
use Midariadev\Multitenant\Console\Commands\SyncPlanCatalogCommand;
use Midariadev\Multitenant\Console\Commands\VerifySubscriptionPeriodsCommand;
use Midariadev\Multitenant\Http\Middleware\EnsureAccountIsActive;
use Midariadev\Multitenant\Http\Middleware\EnsureSubscriptionAllowsWrites;
use Midariadev\Multitenant\Http\Middleware\EnsureUserBelongsToBusiness;

class MultitenantServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/multitenant.php', 'multitenant');
        $this->mergeConfigFrom(__DIR__.'/../config/multitenant-billing.php', 'multitenant-billing');
        $this->app->scoped(BillingManager::class);
    }

    public function boot(Router $router): void
    {
        $router->aliasMiddleware('multitenant.account.active', EnsureAccountIsActive::class);
        $router->aliasMiddleware('multitenant.business', EnsureUserBelongsToBusiness::class);
        $router->aliasMiddleware('multitenant.subscribed', EnsureSubscriptionAllowsWrites::class);

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadRoutesFrom(__DIR__.'/../routes/web.php');
        $this->loadRoutesFrom(__DIR__.'/../routes/webhooks.php');

        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__.'/../config/multitenant.php' => config_path('multitenant.php'),
                __DIR__.'/../config/multitenant-billing.php' => config_path('multitenant-billing.php'),
            ], 'multitenant-config');

            $this->commands([
                ActivateSubscriptionCommand::class,
                CheckBillingPaymentCommand::class,
                DeliverBillingAlertsCommand::class,
                ExpireLapsedSubscriptionsCommand::class,
                ReconcileBillingPaymentRefundsCommand::class,
                ReconcilePendingBillingPaymentsCommand::class,
                SyncPlanCatalogCommand::class,
                VerifySubscriptionPeriodsCommand::class,
            ]);

            if (config('multitenant.schedule_billing')) {
                $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
                    $schedule->command(ReconcilePendingBillingPaymentsCommand::class)->everyFifteenMinutes()->withoutOverlapping()->onOneServer();
                    $schedule->command(ReconcileBillingPaymentRefundsCommand::class)->hourly()->withoutOverlapping(55)->onOneServer();
                    $schedule->command(DeliverBillingAlertsCommand::class)->everyFiveMinutes()->withoutOverlapping(10)->onOneServer();
                    $schedule->command(ExpireLapsedSubscriptionsCommand::class)->hourly()->withoutOverlapping()->onOneServer();
                });
            }
        }
    }
}
