<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\SubscriptionInterval;
use Midariadev\Multitenant\Enums\SubscriptionPeriodClosure;
use Midariadev\Multitenant\Enums\SubscriptionPeriodKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One stretch of a business's commercial history: the trial, or the time on one
 * plan and interval after an activation. Written by `RecordSubscriptionPeriod`
 * inside the same transactions, under the same subscription lock, as the
 * change it records. `kind` says how it began (`SubscriptionPeriodKind`).
 *
 * Open while `closed_at` is null — at most one per subscription. It carries no
 * money: what paid for its days are the coverages that overlap it
 * (`SubscriptionCoverage`), which may have been granted in an earlier period.
 * A reconstructed period was rebuilt from the evidence left before periods
 * were kept; a bound that evidence did not give is null rather than guessed.
 *
 * Platform data about a business's billing, like `Subscription`: no `BusinessScope`.
 *
 * @property string $id
 * @property string $subscription_id
 * @property string $business_id
 * @property string $plan_id
 * @property SubscriptionInterval $interval
 * @property SubscriptionPeriodKind $kind
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property int $ai_credits
 * @property Carbon|null $closed_at
 * @property SubscriptionPeriodClosure|null $closed_reason
 * @property bool $reconstructed
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['subscription_id', 'business_id', 'plan_id', 'interval', 'kind', 'starts_at', 'ends_at', 'ai_credits', 'closed_at', 'closed_reason', 'reconstructed'])]
class SubscriptionPeriod extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'interval' => SubscriptionInterval::class,
            'kind' => SubscriptionPeriodKind::class,
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'ai_credits' => 'integer',
            'closed_at' => 'datetime',
            'closed_reason' => SubscriptionPeriodClosure::class,
            'reconstructed' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    /**
     * The grants of time made while this period was open — a trace only:
     * what paid for its days is every coverage that overlaps it.
     *
     * @return HasMany<SubscriptionCoverage, $this>
     */
    public function grantedCoverages(): HasMany
    {
        return $this->hasMany(SubscriptionCoverage::class, 'granted_in_period_id');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * @param  Builder<SubscriptionPeriod>  $query
     */
    #[Scope]
    protected function open(Builder $query): void
    {
        $query->whereNull('closed_at');
    }
}
