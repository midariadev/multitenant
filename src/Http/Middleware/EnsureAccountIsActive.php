<?php

namespace Midariadev\Multitenant\Http\Middleware;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $guardName = config('multitenant.guard');
        $userModel = config('multitenant.user_model');
        $user = $request->user($guardName);

        if ($user instanceof $userModel && ! $user->isBusinessAccountActive()) {
            $guard = Auth::guard($guardName);

            if ($guard instanceof StatefulGuard) {
                $guard->logout();
            }

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            throw new AuthenticationException(guards: [$guardName]);
        }

        return $next($request);
    }
}
