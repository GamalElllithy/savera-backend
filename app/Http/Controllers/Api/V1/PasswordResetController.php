<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\SaveraApiException;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AccountEmail;
use App\Services\AccountService;
use App\Services\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

/**
 * Forgot/reset password via Laravel's password broker (accounts slice).
 *
 * Host requirements (documented, not invented here): the standard
 * `password_reset_tokens` table, `config/auth.php` passwords.users
 * broker (expiry + throttle), and a working mail driver — the reset
 * link travels by email through the host User model's
 * sendPasswordResetNotification. Tokens are hashed at rest by the
 * broker, expire per host config, and never appear in responses or
 * logs from this code.
 *
 * Enumeration safety: `forgot` answers the identical 200 body whether
 * the email is unknown, known, or disabled, and swallows broker
 * throttle/mail failures into the same response. `reset` answers one
 * generic 422 for unknown email / bad token / expired token alike.
 */
class PasswordResetController extends Controller
{
    public function forgot(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
        ]);
        $email = AccountEmail::normalize($validated['email']);

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user !== null && $user->disabled_at === null) {
            try {
                // Broker throttle (host config) returns RESET_THROTTLED;
                // deliberately indistinguishable from success here.
                Password::sendResetLink(['email' => $user->email]);
            } catch (\Throwable) {
                // Mail misconfiguration must not become an existence
                // oracle (it would only throw for known emails). Log
                // without the address or any token material.
                Log::warning('savera.password_reset_mail_failed');
            }
        }

        return response()->json(['data' => [
            'message_ar' => 'لو البريد الإلكتروني مسجل عندنا، هيوصلك رابط لإعادة تعيين كلمة السر.',
        ]]);
    }

    public function reset(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'email', 'max:190'],
            'token' => ['required', 'string'],
            'password' => ['required', 'string', 'confirmed', AccountService::passwordRule()],
        ]);
        $email = AccountEmail::normalize($validated['email']);

        $user = User::query()->whereRaw('LOWER(email) = ?', [$email])->first();
        if ($user === null || $user->disabled_at !== null) {
            throw $this->invalidToken();
        }

        $status = Password::reset(
            ['email' => $user->email, 'token' => $validated['token'], 'password' => $validated['password']],
            function (User $user, string $password) {
                $user->forceFill([
                    'password' => Hash::make($password),
                    'remember_token' => Str::random(60),
                ])->save();
                // A reset proves mailbox control, not identity for a
                // session: no auto-login. Existing sessions die where
                // the database driver lets us delete them.
                AccountService::deleteOtherSessions($user);
                AuditLogger::log($user->id, 'account.password_reset', $user, null, null);
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw $this->invalidToken();
        }

        return response()->json(['data' => [
            'message_ar' => 'كلمة السر اتغيّرت. سجّل دخولك بالجديدة.',
        ]]);
    }

    private function invalidToken(): SaveraApiException
    {
        return new SaveraApiException('INVALID_RESET_TOKEN',
            'رابط إعادة التعيين مش صالح أو انتهت صلاحيته. اطلب رابط جديد.', 422);
    }
}
