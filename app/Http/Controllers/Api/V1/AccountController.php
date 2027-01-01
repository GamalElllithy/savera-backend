<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Own-account endpoints (accounts slice). All routes sit behind
 * RequireAccountAuthentication (guest = 401 JSON; disabled = 401
 * ACCOUNT_DISABLED). There is deliberately no {id} here: a customer
 * can only ever read/write their own account, so there is no
 * other-customer id to probe.
 */
class AccountController extends Controller
{
    public function __construct(private AccountService $accounts) {}

    public function me(Request $request): JsonResponse
    {
        return response()->json(['data' => AccountService::present($request->user())]);
    }

    public function updateProfile(Request $request): JsonResponse
    {
        // Allowlist: role/disabled_at/email_verified_at are not read.
        $validated = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'email' => ['sometimes', 'required', 'email', 'max:190'],
            'current_password' => ['sometimes', 'nullable', 'string'],
        ]);

        $user = $this->accounts->updateProfile($request->user(), $validated);

        return response()->json(['data' => AccountService::present($user)]);
    }

    public function changePassword(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', AccountService::passwordRule()],
        ]);

        $user = $request->user();
        $this->accounts->changePassword(
            $user,
            $validated['current_password'],
            $validated['password'],
            $request->session()->getId(),
        );
        // New session id after a credential change (fixation hygiene);
        // the user stays logged in on this device.
        $request->session()->regenerate();

        return response()->json(['data' => AccountService::present($user->refresh())]);
    }
}
