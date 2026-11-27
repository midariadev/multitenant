<?php

namespace Midariadev\Multitenant\Models\Scopes;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;
use Illuminate\Support\Facades\Auth;

class BusinessScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $businessId = self::currentBusinessId();

        if ($businessId === null) {
            $builder->whereRaw('1 = 0');

            return;
        }

        $builder->where($model->qualifyColumn('business_id'), $businessId);
    }

    public static function currentBusinessId(): ?string
    {
        $user = Auth::guard(config('multitenant.guard'))->user();
        $userModel = config('multitenant.user_model');

        return $user instanceof $userModel ? $user->currentMembership()?->business_id : null;
    }
}
