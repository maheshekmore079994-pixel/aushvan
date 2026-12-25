<?php

namespace Tests\Feature;

use App\Enums\RoleName;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Bearer-token sign-in for native clients (the Android app); the browser cookie login stays as it was. */
class ApiTokenAuthTest extends TestCase
{
    use RefreshDatabase;

    private const OUTSIDE = 'https://phone.example.net'; // not a shop-network origin: no cookie session is possible

    private function cashier(): User
    {
        $user = $this->userWithRole(RoleName::Cashier);
        $user->forceFill(['username' => 'ravi', 'password' => 'ravi-pass-123'])->save();

        return $user->refresh();
    }

    public function test_native_client_gets_a_bearer_token_and_uses_it(): void
    {
        $this->cashier();

        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/login', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertStatus(403)->assertJson(['code' => 'not_shop_network']);

        $issued = $this->withHeader('Origin', self::OUTSIDE)
            ->postJson('/api/v1/auth/token', ['username' => 'Ravi', 'password' => 'ravi-pass-123', 'device' => 'Redmi 12'])
            ->assertCreated()
            ->assertJsonPath('token_type', 'Bearer')
            ->assertJsonPath('user.username', 'ravi');
        $token = $issued->json('token');
        $this->assertNotEmpty($token);

        $this->flushHeaders();
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($token)->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('username', 'ravi');
        // Permissions follow the role, not the token: a cashier cannot manage users.
        $this->withToken($token)->getJson('/api/v1/users')->assertForbidden();
        $this->withToken($token)->getJson('/api/v1/products')->assertOk();

        $this->assertTrue(AuditLog::where('action', 'auth.login')->exists());
    }

    public function test_device_name_is_optional(): void
    {
        $user = $this->cashier();

        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertCreated()->assertJsonPath('token_type', 'Bearer');
        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123', 'device' => null])
            ->assertCreated();
        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123', 'device' => '  '])
            ->assertCreated();

        $this->assertSame(['device', 'device', 'device'], $user->tokens()->pluck('name')->all());
    }

    public function test_wrong_password_and_switched_off_user_get_no_token(): void
    {
        $user = $this->cashier();

        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'nope'])
            ->assertStatus(422);

        $user->forceFill(['is_active' => false])->save();
        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertStatus(422);
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_repeated_wrong_passwords_lock_the_token_login_too(): void
    {
        $this->cashier();
        for ($i = 0; $i < (int) config('shop.login_attempts_per_minute'); $i++) {
            $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'nope'])->assertStatus(422);
        }
        $this->withHeader('Origin', self::OUTSIDE)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertStatus(429)->assertJson(['code' => 'too_many_attempts']);
    }

    public function test_logout_revokes_only_the_token_used(): void
    {
        $user = $this->cashier();
        $phone = $user->createToken('phone')->plainTextToken;
        $tablet = $user->createToken('tablet')->plainTextToken;

        $this->withToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame(1, $user->tokens()->count());

        $this->flushHeaders();
        $this->app['auth']->forgetGuards(); // a new request from the phone, not the user the test runner still holds
        $this->withToken($phone)->getJson('/api/v1/auth/me')->assertUnauthorized();
        $this->withToken($tablet)->getJson('/api/v1/auth/me')->assertOk();
    }

    public function test_a_switched_off_user_loses_token_access(): void
    {
        $user = $this->cashier();
        $token = $user->createToken('phone')->plainTextToken;
        $user->forceFill(['is_active' => false])->save();

        $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized()->assertJson(['code' => 'account_disabled']);
    }

    /**
     * The Android app's pages live at https://localhost inside the APK (Capacitor), so that is the Origin of
     * every request it makes. Sanctum's default stateful list contains "localhost", which made the live server
     * answer the app's sign-in with "CSRF token mismatch" (419) on 2026-12-25. The app is a bearer client.
     */
    public function test_the_android_app_origin_is_never_a_cookie_session(): void
    {
        $this->cashier();
        $app = 'https://localhost';

        $this->withHeader('Origin', $app)->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'nope'])
            ->assertStatus(422);
        $token = $this->withHeader('Origin', $app)
            ->postJson('/api/v1/auth/token', ['username' => 'ravi', 'password' => 'ravi-pass-123', 'device' => 'Test phone'])
            ->assertCreated()
            ->json('token');

        // Writes with the bearer token carry no CSRF token and must not be asked for one.
        $this->withHeader('Origin', $app)->withToken($token)->postJson('/api/v1/auth/logout')->assertNoContent();

        // The cookie login is refused from that origin, as from any address outside the shop network.
        $this->withHeader('Origin', $app)->postJson('/api/v1/auth/login', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertForbidden()->assertJson(['code' => 'not_shop_network']);
    }

    public function test_the_browser_on_the_development_pc_still_gets_a_cookie_session(): void
    {
        $this->cashier();

        // config('app.url') is http://localhost:8000 in development; the port keeps it apart from the app's origin.
        $this->withHeader('Origin', 'http://localhost:8000')
            ->postJson('/api/v1/auth/login', ['username' => 'ravi', 'password' => 'ravi-pass-123'])
            ->assertOk();
    }
}
