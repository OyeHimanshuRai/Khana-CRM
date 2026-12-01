<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\BlockedIp;
use App\Models\LoginHistory;
use App\Models\User;
use App\Support\AccountAccess;
use App\Support\ApiAbilities;
use App\Support\CurrentShop;
use App\Support\CurrentTenant;
use App\Support\PlanAccess;
use App\Support\Realm;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Signing in from the owner's phone app.
 *
 * ---------------------------------------------------------------------------
 * The same door as /login, minus the session
 * ---------------------------------------------------------------------------
 *
 * Every check the website's sign-in makes is made here, in the same order and for the same reasons
 * (App\Http\Requests\Admin\LoginRequest): the attempt limit, a blocked address, the password, a deactivated
 * account, an unverified address, administrator access, the platform administrator's own door, and the
 * company's standing (suspended, lapsed). Failures are written to the same login history, so the security
 * screen shows an app's attempts beside a browser's.
 *
 * What comes back is a token instead of a cookie. It carries only the abilities this person holds today
 * (ApiAbilities::OWNER_APP), expires, and is one row per phone, so "sign out of this phone" is deleting it.
 */
class AuthController extends Controller
{
    private const MAX_ATTEMPTS = 5;

    /** Days a phone stays signed in before it must sign in again. */
    private const LIFETIME_DAYS = 90;

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:100'],
        ]);

        $email = Str::lower($data['email']);
        $key = Str::transliterate($email.'|'.$request->ip());

        if (RateLimiter::tooManyAttempts($key, self::MAX_ATTEMPTS)) {
            LoginHistory::record(LoginHistory::FAILED, $email, null, 'throttled', $request);

            throw ValidationException::withMessages([
                'email' => 'Too many sign-in attempts. Please try again in '.ceil(RateLimiter::availableIn($key) / 60).' minute(s).',
            ]);
        }

        $fail = function (string $field, string $message, string $reason, ?User $user = null, string $status = LoginHistory::FAILED) use ($key, $email, $request): never {
            RateLimiter::hit($key);
            LoginHistory::record($status, $email, $user, $reason, $request);

            throw ValidationException::withMessages([$field => $message]);
        };

        $user = User::where('email', $email)->first();

        if ($user === null) {
            $fail('email', 'Email does not match our records.', 'unknown_email');
        }

        if (BlockedIp::blocks((string) $request->ip(), $user)) {
            $fail('email', 'Sign-in failed. Please contact your administrator.', 'ip_blocked', $user, LoginHistory::BLOCKED);
        }

        if (! Hash::check($data['password'], $user->password)) {
            $fail('password', 'Password is incorrect.', 'bad_password', $user);
        }

        if (! $user->is_active) {
            $fail('email', 'This account has been deactivated.', 'inactive', $user);
        }

        if ($user->needsEmailVerification()) {
            $fail('account', \App\Support\AccountMessages::unverified($user->email), 'email_unverified', $user);
        }

        if (! $user->is_admin) {
            $fail('email', 'This account does not have administrator access.', 'no_admin_access', $user);
        }

        // The platform's own people use the platform's own sign-in, never a restaurant's app.
        if ($user->isSuperAdmin()) {
            $fail('email', 'Platform administrators sign in on the website.', 'wrong_door', $user);
        }

        Auth::guard(Realm::guardName())->setUser($user);
        [$access, $reason] = AccountAccess::decide($user);
        Auth::guard(Realm::guardName())->forgetUser();
        CurrentTenant::forget();
        CurrentShop::forget();
        PlanAccess::forget();

        if ($access === AccountAccess::REFUSED) {
            $fail('email', $reason, 'account_unavailable', $user);
        }

        RateLimiter::clear($key);

        $abilities = collect(ApiAbilities::OWNER_APP)
            ->filter(fn (string $ability) => ($permission = ApiAbilities::permissionFor($ability)) !== null && $user->can($permission))
            ->values()
            ->all();

        if ($abilities === []) {
            $fail('email', 'This account has nothing the app can show. Ask the owner for access.', 'no_app_access', $user);
        }

        $token = $user->createToken($data['device_name'], $abilities, now()->addDays(self::LIFETIME_DAYS));

        LoginHistory::record(LoginHistory::SUCCESS, $email, $user, 'api', $request);

        $user->forceFill([
            'last_login_at' => now(),
            'last_seen_at' => now(),
            'login_count' => $user->login_count + 1,
        ])->saveQuietly();

        ActivityLog::record('auth.login', 'Signed in to the app ('.$data['device_name'].')', $user);

        return response()->json(['data' => [
            'token' => $token->plainTextToken,
            'expires_at' => $token->accessToken->expires_at?->toIso8601String(),
            'abilities' => $abilities,
            'user' => ['name' => $user->name, 'email' => $user->email],
        ]]);
    }

    /** Sign this phone out: its token is deleted, every other phone stays signed in. */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()?->delete();

        return response()->json(['data' => ['signed_out' => true]]);
    }
}
