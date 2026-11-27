<?php

namespace Midariadev\Multitenant\Concerns;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Midariadev\Multitenant\Enums\BusinessRole;
use Midariadev\Multitenant\Models\Business;
use Midariadev\Multitenant\Models\BusinessMember;

trait HasBusinesses
{
    public function currentBusiness(): BelongsTo
    {
        return $this->belongsTo(Business::class, 'current_business_id');
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(BusinessMember::class, 'user_id');
    }

    public function isBusinessAccountActive(): bool
    {
        return ($this->getAttributes()['deactivated_at'] ?? null) === null;
    }

    public function currentMembership(): ?BusinessMember
    {
        if (! $this->isBusinessAccountActive() || $this->current_business_id === null) {
            return null;
        }

        return $this->memberships()
            ->where('business_id', $this->current_business_id)
            ->where('is_active', true)
            ->first();
    }

    public function businessRole(): ?BusinessRole
    {
        return $this->currentMembership()?->role;
    }

    public function belongsToBusiness(): bool
    {
        return $this->current_business_id !== null;
    }

    public function managesCurrentBusiness(): bool
    {
        return $this->businessRole()?->managesBusiness() === true;
    }
}
