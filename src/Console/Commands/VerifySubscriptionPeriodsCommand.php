<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\VerifySubscriptionPeriods;
use Illuminate\Console\Command;

/**
 * Checks the subscription history (`VerifySubscriptionPeriods`). Fails only
 * on errors — data periods were kept for that breaks their rules — and lists
 * apart, without failing, what is historical and could not be rebuilt.
 * Read only.
 */
class VerifySubscriptionPeriodsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:verify-subscription-periods';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Check the subscription periods and coverages and their links to payments';

    /**
     * Execute the console command.
     */
    public function handle(VerifySubscriptionPeriods $verify): int
    {
        $result = $verify->handle();

        if ($result['historical'] !== []) {
            $this->line('Historical, not rebuilt (expected, left as it is)');
            $this->table(['Finding', 'Count'], collect($result['historical'])
                ->map(fn (int $count, string $finding): array => [$finding, $count])
                ->values()->all());
        }

        if ($result['errors'] === []) {
            $this->info('No integrity errors.');

            return self::SUCCESS;
        }

        $this->error('Integrity errors found');
        $this->table(['Error', 'Count', 'Ids (first 10)'], collect($result['errors'])
            ->map(fn (array $ids, string $error): array => [$error, count($ids), implode(', ', array_slice($ids, 0, 10))])
            ->values()->all());

        return self::FAILURE;
    }
}
