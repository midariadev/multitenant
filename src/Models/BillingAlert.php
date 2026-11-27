<?php

namespace Midariadev\Multitenant\Models;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Something billing has to tell a person, written down before it is said
 * (see the `billing_alerts` migration). Raised by
 * `Midariadev\Multitenant\Actions\Billing\RaiseBillingAlert` — inside the transaction of the
 * write it is about, when there is one — and said exactly once it is sent by
 * `Midariadev\Multitenant\Actions\Billing\DeliverBillingAlerts`; never written by hand.
 *
 * Platform data with no business_id, like the payment it may be about.
 *
 * @property string $id
 * @property string $idempotency_key
 * @property string $kind
 * @property string $occurrence
 * @property string|null $provider
 * @property string|null $billing_payment_id
 * @property string $summary
 * @property string $message
 * @property array<string, mixed>|null $context
 * @property int $attempts
 * @property Carbon $available_at
 * @property Carbon|null $claimed_at
 * @property Carbon|null $sent_at
 * @property string|null $last_error
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read BillingPayment|null $payment
 */
class BillingAlert extends Model
{
    use HasUlids;

    /** @var list<string> */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'claimed_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<BillingPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(BillingPayment::class, 'billing_payment_id');
    }

    /**
     * The hash an occurrence is stored under: what makes two alerts the same.
     */
    public static function keyFor(string $occurrence): string
    {
        return hash('sha256', $occurrence);
    }
}
