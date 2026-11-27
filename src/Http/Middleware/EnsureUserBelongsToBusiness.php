<?php

namespace Midariadev\Multitenant\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserBelongsToBusiness
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user(config('multitenant.guard'));
        $userModel = config('multitenant.user_model');

        abort_unless($user instanceof $userModel, 401);

        abort_unless($user->isBusinessAccountActive(), 403);

        if ($user->currentMembership() !== null) {
            return $next($request);
        }

        if ($user->belongsToBusiness()) {
            $user->newQuery()->whereKey($user->getKey())
                ->where('current_business_id', $user->current_business_id)
                ->update(['current_business_id' => null]);
            $user->refresh();
        }

        $route = config('multitenant.onboarding_route');

        if ($route !== null && ! $request->expectsJson()) {
            return redirect()->route($route);
        }

        abort(403, __('An active business membership is required.'));
    }
}
