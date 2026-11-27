<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Actions\Billing\DeliverBillingAlerts;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Sends the billing alerts that were written down but not said: their
 * sending failed, or the process died between the write and the send (see
 * `DeliverBillingAlerts`). The scheduler runs it every five minutes
 * (`routes/console.php`).
 *
 * It fails when an alert it tried could not be sent in this run, or one has
 * waited longer than `billing.alerts.stale_after_minutes`, so the
 * scheduler's failure hook and the cron monitor show that alerts are not
 * getting out — not for one that is merely backing off, or one another sender
 * holds. An exception — the database or the alerts table missing — is not
 * caught, and exits with an error too.
 */
class DeliverBillingAlertsCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:deliver-alerts {--limit= : Most alerts to send in this run}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send the billing alerts that were recorded but could not be sent yet';

    /**
     * Execute the console command.
     */
    public function handle(DeliverBillingAlerts $deliver): int
    {
        $option = $this->option('limit');
        $limit = $option === null ? null : filter_var((string) $option, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        if ($limit === false) {
            $this->error('The limit must be a positive whole number.');

            return self::FAILURE;
        }

        $result = $deliver->pending($limit);

        if ($result['sent'] > 0 || $result['failed'] > 0 || $result['stale'] > 0) {
            Log::info('Billing alerts delivered.', $result);
        }

        $this->table(['', 'Alerts'], array_map(fn (string $key, int $count): array => [$key, $count], array_keys($result), $result));

        if ($result['failed'] > 0) {
            $this->error("{$result['failed']} billing alert(s) could not be sent; they are kept and will be tried again.");
        }

        if ($result['stale'] > 0) {
            $this->error("{$result['stale']} billing alert(s) have not been sent for too long.");
        }

        return $result['failed'] > 0 || $result['stale'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
