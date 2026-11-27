<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\DeliverBillingAlerts;
use Midariadev\Multitenant\Actions\Billing\ReconcileBillingPaymentRefunds;
use Midariadev\Multitenant\Actions\Billing\RefundReconciliationReport;
use Illuminate\Console\Command;

/**
 * Asks each provider that can give money back about refunds and disputes
 * its webhooks may not have brought, and records what is missing — the
 * safety net under the refund webhooks (see `ReconcileBillingPaymentRefunds`).
 * The scheduler runs it every hour (`routes/console.php`).
 *
 * `--dry-run` asks the same questions and writes nothing — no refund, no
 * alert, nothing in the cache — and lists what it would do; `--order` (with
 * `--provider`) looks at one order only.
 *
 * It fails whenever something failed (`RefundReconciliationReport::hasFailed()`):
 * a request the provider refused (401/403), rate limited (429), failed (5xx),
 * did not answer in time, or answered unusably, or an order that could not be
 * read. The exit code is what the scheduler's failure hook and the cron
 * monitor go by. A run that only spent its request budget succeeds: the next
 * runs read the rest, and a streak of incomplete runs is alerted. An
 * exception — the database or the alerts table missing — is not caught here,
 * and exits with an error too.
 */
class ReconcileBillingPaymentRefundsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:reconcile-refunds
        {--dry-run : Ask the provider and say what would be done, without writing anything}
        {--provider= : Only this provider (a billing.drivers key)}
        {--order= : Only this order of the provider, and its disputes (needs --provider)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ask payment providers about refunds and disputes whose webhook may have been lost';

    /**
     * Execute the console command.
     */
    public function handle(ReconcileBillingPaymentRefunds $reconcile, DeliverBillingAlerts $deliver): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $provider = $this->stringOption('provider');
        $order = $this->stringOption('order');

        if ($order !== null && $provider === null) {
            $this->error('An order is reconciled for one provider: pass --provider as well.');

            return self::FAILURE;
        }

        if ($order !== null && preg_match('/^[A-Za-z0-9-]{1,64}$/', $order) !== 1) {
            $this->error('The order must be the provider\'s id of it.');

            return self::FAILURE;
        }

        if (! $dryRun) {
            // What earlier runs or webhooks could not say, first.
            $deliver->pending();
        }

        $reports = $reconcile->handle($dryRun, $provider, $order);

        if ($reports === []) {
            $this->info('No provider has refunds to reconcile here.');

            return self::SUCCESS;
        }

        foreach ($reports as $report) {
            $this->render($report);
        }

        $failed = collect($reports)->filter(fn (RefundReconciliationReport $report): bool => $report->hasFailed());

        foreach ($failed as $report) {
            $this->error("The refund reconciliation of {$report->provider} failed: {$report->errors} request(s) failed, {$report->unreadable} order(s) unreadable".($report->stopped === null ? '' : ", stopped ({$report->stopped})").'.');
        }

        return $failed->isEmpty() ? self::SUCCESS : self::FAILURE;
    }

    private function render(RefundReconciliationReport $report): void
    {
        $this->line(($report->dryRun ? '[dry run] ' : '')."Refunds of {$report->provider}, run {$report->run}");

        $this->table(['', 'Count'], array_map(
            fn (string $key, mixed $value): array => [str_replace('_', ' ', $key), is_bool($value) ? ($value ? 'yes' : 'no') : (string) ($value ?? '—')],
            array_keys($report->toArray()),
            $report->toArray(),
        ));

        if ($report->lines !== [] && ($report->dryRun || $this->option('order') !== null)) {
            $columns = collect($report->lines)->flatMap(fn (array $line): array => array_keys($line))->unique()->values()->all();

            $this->table($columns, array_map(
                fn (array $line): array => array_map(fn (string $column): string => (string) ($line[$column] ?? '—'), $columns),
                $report->lines,
            ));
        }
    }

    private function stringOption(string $name): ?string
    {
        $value = $this->option($name);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
