<?php

namespace Midariadev\Multitenant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Midariadev\Multitenant\Actions\Businesses\AcceptBusinessInvitation;
use Midariadev\Multitenant\Models\BusinessInvitation;

class BusinessInvitationController
{
    public function show(Request $request, string $token): JsonResponse
    {
        $invitation = $this->invitation($request, $token);

        return response()->json([
            'business' => $invitation->business->name,
            'role' => $invitation->role->value,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ])->header('Cache-Control', 'no-store');
    }

    public function accept(Request $request, string $token, AcceptBusinessInvitation $accept): Response
    {
        $accept->handle($this->invitation($request, $token), $request->user(config('multitenant.guard')));

        return response()->noContent();
    }

    private function invitation(Request $request, string $token): BusinessInvitation
    {
        $user = $request->user(config('multitenant.guard'));
        $userModel = config('multitenant.user_model');
        abort_unless($user instanceof $userModel, 401);

        $invitation = BusinessInvitation::query()->where('token', BusinessInvitation::hashToken($token))->firstOrFail();
        abort_if($invitation->hasExpired() || strcasecmp($invitation->email, $user->email) !== 0, 404);

        return $invitation;
    }
}
