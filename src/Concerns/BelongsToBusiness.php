<?php

namespace Midariadev\Multitenant\Concerns;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\Scopes\BusinessScope;

trait BelongsToBusiness
{
    protected static function bootBelongsToBusiness(): void
    {
        static::addGlobalScope(new BusinessScope);

        static::creating(function ($model): void {
            $businessId = BusinessScope::currentBusinessId();

            if ($businessId === null || ($model->business_id !== null && $model->business_id !== $businessId)) {
                throw new AuthorizationException;
            }

            $model->business_id = $businessId;
        });

        static::updating(function ($model): void {
            if ($model->isDirty('business_id')) {
                throw new AuthorizationException;
            }
        });
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}
