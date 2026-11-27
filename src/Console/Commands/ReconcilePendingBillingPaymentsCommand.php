<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\ReconcilePendingBillingPayments;
use Midariadev\Multitenant\Actions\Billing\ReportStalledBillingPayments;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Asks the provider about payments still Pending and settles what it says —
 * the safety net under the webhook (see `ReconcilePendingBillingPayments`).
 * The scheduler runs it every fifteen minutes (`routes/console.php`).
 *
 * It succeeds when the run got through, even if some payments could not be
 * reconciled: those are counted and logged, and the next run asks again.
 * What a run cannot fix on its own is reported to the error tracker
 * (`ReportStalledBillingPayments`), and the command fails only when the
 * reconciliation itself keeps failing — so the cron monitor flags that, but
 * not a single timeout or a payment that is merely slow.
 */
class ReconcilePendingBillingPaymentsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:reconcile-pending {--limit= : Most payments to ask the provider about in this run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ask the payment provider about pending payments whose webhook never arrived';

    /**
     * Execute the console command.
     */
    public function handle(ReconcilePendingBillingPayments $reconcile, ReportStalledBillingPayments $reportStalled): int
    {
        $option = $this->option('limit');
        $limit = $option === null ? null : filter_var((string) $option, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);

        if ($limit === false) {
            $this->error('The limit must be a whole number.');

            return self::FAILURE;
        }

        $report = $reconcile->handle($limit);

        Log::info('Pending billing payments reconciled.', ['reconciliation_run' => $report->run, ...$report->toArray()]);

        $this->table(['', 'Payments'], array_map(
            fn (string $key, int $count): array => [str_replace('_', ' ', $key), $count],
            array_keys($report->toArray()),
            $report->toArray(),
        ));

        if ($reportStalled->handle($report)) {
            $this->error('The reconciliation keeps failing; it was reported.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
