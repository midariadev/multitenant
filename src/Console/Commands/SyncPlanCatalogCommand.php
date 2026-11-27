<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\SyncPlanCatalog;
use Illuminate\Console\Command;
use Illuminate\Console\ConfirmableTrait;

/**
 * Shows how the plans in the database differ from the catalogue and, only
 * with `--write`, applies the catalogue's name, monthly price, seats and
 * credits to them (`SyncPlanCatalog`). Prices are what checkouts charge from
 * then on: in production writing asks for confirmation, and it is not to be
 * run there before the taxes on those prices are decided.
 */
class SyncPlanCatalogCommand extends Command
{
    use ConfirmableTrait;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:sync-plans
        {--write : Apply the catalogue to the plans; without it nothing is changed}
        {--force : Write in production without asking}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Compare the plans in the database with the catalogue and, with --write, apply its names, prices, seats and credits';

    /**
     * Execute the console command.
     */
    public function handle(SyncPlanCatalog $sync): int
    {
        $write = (bool) $this->option('write');

        if ($write && ! $this->conbusinessToProceed('Plan prices change what every checkout charges from now on.')) {
            return self::FAILURE;
        }

        $report = $sync->handle($write);

        if ($report['changes'] === []) {
            $this->info('The plans already match the catalogue.');
        } else {
            $this->info($write
                ? 'The plans now match the catalogue.'
                : 'Inspection only: nothing was written. Run with --write to apply.');

            $this->table(['Plan', 'Column', 'Database', 'Catalogue'], array_map(
                fn (array $change): array => [$change['plan'], $change['column'], $change['from'], $change['to']],
                $report['changes'],
            ));
        }

        foreach ($report['missing'] as $code) {
            $this->warn("Plan [{$code}] is not in the database: the plan seeder creates it, with its features.");
        }

        return self::SUCCESS;
    }
}
