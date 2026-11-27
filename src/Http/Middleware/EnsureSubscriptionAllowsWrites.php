<?php

namespace Midariadev\Multitenant\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSubscriptionAllowsWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if (in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return $next($request);
        }

        $user = $request->user(config('multitenant.guard'));
        $userModel = config('multitenant.user_model');
        abort_unless($user instanceof $userModel && $user->currentMembership() !== null, 403);

        $subscription = $user->currentBusiness?->subscription;
        abort_unless($subscription?->allowsWrites(), 403, __('An active subscription is required.'));

        return $next($request);
    }
}
