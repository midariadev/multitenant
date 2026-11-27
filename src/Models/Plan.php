<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\AiModelTier;
use Midariadev\Multitenant\Enums\PlanFeature;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use LogicException;

/**
 * Something the application sells: a monthly price, how many people may use it, how
 * many AI credits each month includes, the model tier it grants and which
 * features it includes (`plan_features`).
 *
 * Platform data, shared by every business — no business_id, no BusinessScope. The row is
 * the source of truth: `config/billing.php` only seeds what is missing.
 *
 * @property string $id
 * @property string $code
 * @property string $name
 * @property int $monthly_price
 * @property string $currency
 * @property int $max_users
 * @property int $ai_credits
 * @property AiModelTier $ai_model_tier
 * @property bool $is_active
 * @property int $sort_order
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Collection<int, PlanEntitlement> $entitlements
 */
#[Fillable(['code', 'name', 'monthly_price', 'currency', 'max_users', 'ai_credits', 'ai_model_tier', 'is_active', 'sort_order'])]
class Plan extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'monthly_price' => 'integer',
            'max_users' => 'integer',
            'ai_credits' => 'integer',
            'ai_model_tier' => AiModelTier::class,
            'is_active' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<PlanEntitlement, $this>
     */
    public function entitlements(): HasMany
    {
        return $this->hasMany(PlanEntitlement::class);
    }

    /**
     * Whether this plan includes a feature. A feature the plan says nothing
     * about is not included.
     */
    public function includes(PlanFeature|string $feature): bool
    {
        $code = $feature instanceof PlanFeature ? $feature->value : $feature;

        return $this->entitlements->contains(
            fn (PlanEntitlement $entitlement): bool => $entitlement->feature === $code && $entitlement->enabled,
        );
    }

    /**
     * The plan a new business's trial runs on (`billing.default_plan`).
     */
    public static function default(): self
    {
        return self::byCode((string) config('multitenant-billing.default_plan'))
            ?? throw new LogicException('The default plan ['.config('multitenant-billing.default_plan').'] does not exist. Run the PlanSeeder.');
    }

    /**
     * A plan by its code, or by a name it had before plans were rows.
     */
    public static function byCode(string $code): ?self
    {
        $code = config("multitenant-billing.legacy_plans.{$code}") ?? $code;

        return self::query()->where('code', $code)->first();
    }
}
