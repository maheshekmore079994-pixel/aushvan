<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\SetUpShop;
use App\Domain\Shared\Audit;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\SetupRequest;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    /** A bcrypt hash of nothing anyone types, checked when the username is unknown (keeps the timing equal). */
    private const NOBODY_HASH = '$2y$12$7Wh5Q0bu0N..yZ1jr5Vg9OkOJnejvFFL7/vaNI9/pCXl9Y1t5gxAi';

    /** Public: tells the screen whether to show first-run setup or login. */
    public function status(): JsonResponse
    {
        return response()->json([
            'needs_setup' => ! User::withTrashed()->exists(),
            'languages' => config('shop.languages'),
        ]);
    }

    public function setup(SetupRequest $request, SetUpShop $setUpShop): JsonResponse
    {
        if (User::withTrashed()->exists()) {
            return response()->json(['code' => 'already_set_up', 'message' => 'The shop is already set up.'], 409);
        }

        $owner = $setUpShop->handle($request->validated());

        // The browser on the shop network gets a session at once; a request without one (the Android app, a
        // script) has made the shop all the same and signs in with a token next.
        if ($request->hasSession()) {
            Auth::guard('web')->login($owner);
            $request->session()->regenerate();
        }

        return response()->json($this->profile($owner), 201);
    }

    public function login(Request $request): JsonResponse
    {
        // Only the app's own front end (the shop PC, a device on the shop's network, a listed host) gets a
        // session; an unknown origin gets a plain refusal instead of a server error (D-058).
        if (! $request->hasSession()) {
            return response()->json([
                'code' => 'not_shop_network',
                'message' => 'Sign in from the shop PC or a device on the shop Wi-Fi.',
            ], 403);
        }

        $user = $this->checkCredentials($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('auth.login', $user);

        return response()->json($this->profile($user));
    }

    /**
     * Native clients (the Android app, a desktop shell) sign in here and get a bearer token for /api/v1.
     * Same credential rules, lock-out and audit as the browser login; no session, so the shop-network
     * rule for cookies does not apply. Every later request carries `Authorization: Bearer <token>`.
     */
    public function token(Request $request): JsonResponse
    {
        $user = $this->checkCredentials($request);
        if ($user instanceof JsonResponse) {
            return $user;
        }

        $device = trim((string) ($request->validate(['device' => ['nullable', 'string', 'max:100']])['device'] ?? ''));
        if ($device === '') {
            $device = 'device';
        }
        $token = $user->createToken($device);
        $user->forceFill(['last_login_at' => now()])->save();
        Audit::log('auth.login', $user, new: ['device' => $device, 'token_id' => $token->accessToken->id]);

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'user' => $this->profile($user),
        ], 201);
    }

    /**
     * Shared by the browser login and the token login. Returns the user, or the 429 answer when the
     * username/address pair is locked out; throws the validation error for a wrong username or password.
     */
    private function checkCredentials(Request $request): User|JsonResponse
    {
        $data = $request->validate([
            'username' => ['required', 'string', 'max:50'],
            'password' => ['required', 'string', 'max:100'],
        ]);

        $username = strtolower(trim($data['username']));
        $throttleKey = 'login:'.$username.'|'.$request->ip();
        $maxAttempts = (int) config('shop.login_attempts_per_minute');

        if (RateLimiter::tooManyAttempts($throttleKey, $maxAttempts)) {
            return response()->json([
                'code' => 'too_many_attempts',
                'message' => 'Too many wrong attempts. Please wait and try again.',
                'retry_after' => RateLimiter::availableIn($throttleKey),
            ], 429);
        }

        $user = User::where('username', $username)->first();

        // Same answer — and the same time taken — for unknown user, wrong password and disabled user, so a
        // username cannot be guessed from a faster refusal.
        $hash = $user?->password ?? self::NOBODY_HASH;
        if (! Hash::check($data['password'], $hash) || $user === null || ! $user->is_active) {
            RateLimiter::hit($throttleKey, 60);
            Audit::log('auth.login_failed', $user, new: ['username' => $username], userId: $user?->id, storeId: $user?->store_id);

            throw ValidationException::withMessages(['username' => 'Wrong username or password.']);
        }

        RateLimiter::clear($throttleKey);

        return $user;
    }

    /** Ends the browser session, or revokes the bearer token the request came with. */
    public function logout(Request $request): JsonResponse
    {
        $user = $request->user();
        $token = $user->currentAccessToken();
        if ($token instanceof PersonalAccessToken) {
            Audit::log('auth.logout', $user, new: ['token_id' => $token->id]);
            $token->delete();

            return response()->json(null, 204);
        }

        Audit::log('auth.logout', $user);
        Auth::guard('web')->logout();
        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        return response()->json(null, 204);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request->user()));
    }

    public function updateLocale(Request $request): JsonResponse
    {
        $data = $request->validate(['locale' => ['required', Rule::in(config('shop.languages'))]]);
        $request->user()->update($data);

        return response()->json($this->profile($request->user()));
    }

    /** Screen preferences that follow the user to any device (only known keys are kept). */
    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate(['menu_collapsed' => ['nullable', 'boolean']]);
        $user = $request->user();
        $user->update(['preferences' => array_filter(array_merge($user->preferences ?? [], $data), fn ($v) => $v !== null)]);

        return response()->json($this->profile($user->refresh()));
    }

    /** @return array<string, mixed> */
    private function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'username' => $user->username,
            'locale' => $user->locale,
            'preferences' => (object) ($user->preferences ?? []),
            'is_pharmacist' => $user->is_pharmacist,
            'roles' => $user->getRoleNames()->values(),
            'permissions' => $user->effectivePermissions(),
            // The sale screen shows the discount box only when this is above zero (the server checks again).
            'discount_limit_percent' => $user->can(Permission::SALES_CREATE) ? SaleController::discountLimit($user) : 0,
            'store' => [
                'id' => $user->store->id,
                'name' => $user->store->name,
                'village' => $user->store->village,
            ],
        ];
    }
}
