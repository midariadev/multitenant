<?php

namespace Midariadev\Multitenant\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Midariadev\Multitenant\Actions\Businesses\CreateBusiness;
use Midariadev\Multitenant\Models\Business;

class BusinessOnboardingController
{
    public function store(Request $request, CreateBusiness $create): JsonResponse
    {
        $user = $request->user(config('multitenant.guard'));
        $userModel = config('multitenant.user_model');
        abort_unless($user instanceof $userModel, 401);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'timezone' => ['sometimes', 'required', 'string', 'timezone'],
        ]);

        $business = $create->handle($user, $data['name'], $data['timezone'] ?? Business::DEFAULT_TIMEZONE);

        return response()->json($business, 201);
    }
}
