<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * Session authentication for the JSON account API (/api/v1/account/*).
 *
 * Deliberately NOT Laravel's stock 'auth' middleware: that middleware
 * redirects a guest browser request (no Accept: application/json) to
 * the named 'login' route, and this package defines no such route, so
 * the redirect target lookup throws and the guest gets a 500 instead
 * of a 401. These endpoints are API-only — there is no HTML login page
 * to redirect to — so a guest always gets the same 401 JSON body,
 * whatever the Accept header says.
 *
 * Referenced by class name in routes/savera-api.php, so the host app
 * needs no middleware-alias registration in bootstrap/app.php (one
 * less integration step that can be missed and turn into a 500).
 * Throttles, CSRF (web group) and policies are unchanged.
 */
class RequireAccountAuthentication
{
    public function handle(Request $request, Closure $next, ?string $guard = null): mixed
    {
        $user = Auth::guard($guard)->user();

        if ($user === null) {
            return $this->unauthenticated();
        }

        if (($user->disabled_at ?? null) !== null) {
            // Disabled mid-session: end the session now instead of
            // letting a deactivated account ride its cookie. Same 401
            // family as guest, distinct code so the frontend can show
            // "account disabled" copy to the (already identified) user.
            Auth::guard($guard)->logout();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json([
                'error' => [
                    'code' => 'ACCOUNT_DISABLED',
                    'message_ar' => 'الحساب ده معطّل. تواصل مع المتجر لو ده غلط.',
                    'details' => [],
                ],
            ], 401);
        }

        if ($guard !== null) {
            Auth::shouldUse($guard);
        }

        // Mirror the stock Authenticate middleware: downstream
        // $request->user() resolves the user this guard authenticated.
        $request->setUserResolver(
            fn (?string $requestedGuard = null) => $requestedGuard === null || $requestedGuard === $guard
                ? $user
                : Auth::guard($requestedGuard)->user()
        );

        return $next($request);
    }

    private function unauthenticated(): JsonResponse
    {
        // Same envelope as SaveraApiException (spec §6), so clients
        // handle one error shape for every API failure.
        return response()->json([
            'error' => [
                'code' => 'UNAUTHENTICATED',
                'message_ar' => 'لازم تسجل دخول الأول.',
                'details' => [],
            ],
        ], 401);
    }
}
