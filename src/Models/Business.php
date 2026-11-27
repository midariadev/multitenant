<?php

namespace Midariadev\Multitenant\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['name', 'timezone'])]
class Business extends Model
{
    use HasUlids;

    public const DEFAULT_TIMEZONE = 'America/Bogota';

    protected $attributes = ['timezone' => self::DEFAULT_TIMEZONE];

    public function today(): CarbonImmutable
    {
        return CarbonImmutable::parse(CarbonImmutable::now($this->timezone)->toDateString());
    }

    public function subscription(): HasOne
    {
        return $this->hasOne(Subscription::class);
    }

    public function members(): HasMany
    {
        return $this->hasMany(BusinessMember::class);
    }

    public function invitations(): HasMany
    {
        return $this->hasMany(BusinessInvitation::class);
    }
}
