<?php

namespace Midariadev\Multitenant\Console\Commands;

use Midariadev\Multitenant\Billing\BillingManager;
use Midariadev\Multitenant\Billing\Data\PaymentResponse;
use Midariadev\Multitenant\Billing\Exceptions\BillingException;
use Midariadev\Multitenant\Models\BillingPayment;
use Illuminate\Console\Command;

/**
 * Asks a payment's provider what it knows about one existing billing payment
 * — by the provider's id, or by the application's own reference — and prints the
 * answer next to the local row. It only reads: nothing is settled, stored or
 * activated. It is how an operator checks, after a real payment, that the
 * lookups reconciliation depends on still answer as expected.
 *
 * The payment is named by its the application id, so the reference asked about is
 * always the row's own. Only ids, status, amount and currency are printed —
 * never a key, a header, the customer or the provider's metadata.
 */
class CheckBillingPaymentCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'billing:check-payment
        {payment : The billing payment id (not a reference)}
        {--by-reference : Search by the payment\'s reference even when its provider id is known}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Ask the payment provider about a billing payment, read only';

    /**
     * Execute the console command.
     */
    public function handle(BillingManager $billing): int
    {
        $payment = BillingPayment::query()->find($this->argument('payment'));

        if ($payment === null) {
            $this->error('No billing payment has that id.');

            return self::FAILURE;
        }

        $byReference = $this->option('by-reference') || $payment->provider_payment_id === null;

        try {
            $driver = $billing->driver($payment->provider);
            $answer = $byReference
                ? $driver->findPaymentByReference($payment->reference)
                : $driver->getPayment((string) $payment->provider_payment_id);
        } catch (BillingException $exception) {
            $details = method_exists($exception, 'context') ? (array) $exception->context() : [];

            $this->error(sprintf('The provider could not answer (%s): %s', $details['kind'] ?? $exception::class, $exception->getMessage()));

            if (isset($details['status'])) {
                $this->line('HTTP status: '.$details['status']);
            }

            return self::FAILURE;
        }

        $this->line(sprintf('Asked %s %s.', $payment->provider, $byReference ? 'by reference' : 'by provider payment id'));
        $this->line('Results: '.($answer === null ? 0 : 1));

        $this->table(['', 'the application', 'Provider', 'Match'], $this->rows($payment, $answer));

        return self::SUCCESS;
    }

    /**
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private function rows(BillingPayment $payment, ?PaymentResponse $answer): array
    {
        $local = [
            'transaction id' => (string) $payment->provider_payment_id,
            'reference' => $payment->reference,
            'status' => $payment->status->value,
            'amount' => (string) $payment->amount,
            'currency' => $payment->currency,
        ];

        $remote = $answer === null ? [] : [
            'transaction id' => $answer->paymentId,
            'reference' => $answer->reference,
            'status' => $answer->status->value,
            'amount' => (string) $answer->amount,
            'currency' => $answer->currency,
        ];

        $rows = [];

        foreach ($local as $field => $value) {
            $theirs = $remote[$field] ?? '—';
            $rows[] = [$field, $value === '' ? '—' : $value, $theirs, match (true) {
                $answer === null => '',
                $field === 'transaction id' && $value === '' => 'new',
                $field === 'status' => $value === $theirs ? 'yes' : 'differs',
                default => $value === $theirs ? 'yes' : 'NO',
            }];
        }

        return $rows;
    }
}
