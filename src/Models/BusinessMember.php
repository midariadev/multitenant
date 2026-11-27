<?php

namespace Midariadev\Multitenant\Models;

use Midariadev\Multitenant\Enums\BusinessRole;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $id
 * @property string $business_id
 * @property int $user_id
 * @property BusinessRole $role
 * @property bool $is_active
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['business_id', 'user_id', 'role', 'is_active'])]
class BusinessMember extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'role' => BusinessRole::class,
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Business, $this>
     */
    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    /**
     * @return BelongsTo<Model, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(config('multitenant.user_model'), 'user_id');
    }
}
