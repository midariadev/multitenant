<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\ExpireLapsedSubscriptions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Stores as Expired the paid subscriptions whose period ended (see
 * `ExpireLapsedSubscriptions`). The scheduler runs it every hour
 * (`routes/console.php`); access does not wait for it, since it already
 * stopped at `ends_at`.
 */
class ExpireLapsedSubscriptionsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:expire-subscriptions';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Mark as expired the subscriptions whose paid period has ended';

    /**
     * Execute the console command.
     */
    public function handle(ExpireLapsedSubscriptions $expire): int
    {
        $expired = $expire->handle();

        if ($expired > 0) {
            Log::info('Lapsed subscriptions expired.', ['expired' => $expired]);
        }

        $this->info("Expired {$expired} subscription(s).");

        return self::SUCCESS;
    }
}
