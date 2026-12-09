<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

/**
 * Phase 8 security review, kept as a test so it stays true: every API route except the few public ones needs a
 * signed-in, active user, and every route that changes data names its permission in the route (`can:`) or in a
 * place listed here, so a new endpoint cannot slip in unprotected (SECURITY_AND_BACKUP "Checks before go-live").
 */
class RouteSecurityTest extends TestCase
{
    use RefreshDatabase;

    /** Routes anyone may call, and why. */
    private const PUBLIC = [
        'GET api/v1/app/status' => 'tells the screen whether the shop is set up',
        'POST api/v1/setup' => 'first-run shop setup; refuses once a shop exists',
        'POST api/v1/auth/login' => 'sign in (throttled)',
        'POST api/v1/auth/token' => 'sign in from the Android app (throttled)',
        'GET api/v1/files/{attachment}' => 'uploaded file through a signed, expiring link',
    ];

    /**
     * Data-changing routes whose permission check is not a `can:` middleware. Each one must say where the check is.
     * Adding to this list is a review decision, not a shortcut.
     */
    private const CHECKED_ELSEWHERE = [
        'POST api/v1/auth/logout' => 'any signed-in user may sign out',
        'PUT api/v1/auth/locale' => 'own preference',
        'PUT api/v1/auth/preferences' => 'own preference',
        'POST api/v1/attachments' => 'AttachmentController::owner() – permission of the product / purchase / prescription',
        'DELETE api/v1/attachments/{attachment}' => 'AttachmentController::owner()',
        'POST api/v1/products' => 'ProductRequest::authorize() – products.manage or medicines.manage for a medicine',
        'PUT api/v1/products/{product}' => 'ProductRequest::authorize()',
        'POST api/v1/products/{product}/barcode' => 'ProductController::makeBarcode() – products.manage or medicines.manage',
        'POST api/v1/backups' => 'BackupController – backup.manage checked in the controller (every backup route)',
        'POST api/v1/backups/auto' => 'BackupController – backup.manage',
        'PUT api/v1/backups/folder' => 'BackupController – backup.manage',
        'POST api/v1/backups/{backup}/restore' => 'BackupController::restore() – owner only, password, typed RESTORE',
        'POST api/v1/roles' => 'RoleController – owner only (Gate::before gives the owner everything; others are refused in the controller)',
        'PUT api/v1/roles/{role}' => 'RoleController – owner only',
        'DELETE api/v1/roles/{role}' => 'RoleController – owner only',
        'POST api/v1/users' => 'UserController – users.manage checked in the controller; owner role only by an owner',
        'PUT api/v1/users/{user}' => 'UserController – users.manage; a manager cannot make themselves owner',
        'PUT api/v1/store' => 'can:settings.manage on the route (listed because the test reads the route group)',
    ];

    /** @return array<string, Route> */
    private function apiRoutes(): array
    {
        $routes = [];
        foreach (Router::getRoutes() as $route) {
            /** @var Route $route */
            if (! str_starts_with($route->uri(), 'api/v1')) {
                continue;
            }
            foreach ($route->methods() as $method) {
                if ($method !== 'HEAD') {
                    $routes["{$method} {$route->uri()}"] = $route;
                }
            }
        }
        ksort($routes);

        return $routes;
    }

    public function test_every_api_route_except_the_public_ones_needs_a_signed_in_active_user(): void
    {
        $open = [];
        foreach ($this->apiRoutes() as $name => $route) {
            $middleware = $route->gatherMiddleware();
            $authenticated = in_array('auth:sanctum', $middleware, true) && in_array('active', $middleware, true);
            if (! $authenticated && ! array_key_exists($name, self::PUBLIC)) {
                $open[] = $name;
            }
            if ($authenticated && array_key_exists($name, self::PUBLIC)) {
                $this->fail("{$name} is listed as public but is behind sign-in; update the list.");
            }
        }
        $this->assertSame([], $open, 'Routes reachable without sign-in that are not on the public list: '.implode(', ', $open));
        $this->assertCount(count(self::PUBLIC), array_filter(array_keys(self::PUBLIC), fn ($name) => array_key_exists($name, $this->apiRoutes())), 'A public route in the list no longer exists.');
    }

    public function test_every_route_that_changes_data_names_its_permission(): void
    {
        $unnamed = [];
        foreach ($this->apiRoutes() as $name => $route) {
            if (str_starts_with($name, 'GET ') || array_key_exists($name, self::PUBLIC)) {
                continue;
            }
            $hasCan = collect($route->gatherMiddleware())->contains(fn (string $m) => str_starts_with($m, 'can:'));
            if (! $hasCan && ! array_key_exists($name, self::CHECKED_ELSEWHERE)) {
                $unnamed[] = $name;
            }
        }
        $this->assertSame([], $unnamed, 'Data-changing routes without a can: middleware and not explained in CHECKED_ELSEWHERE: '.implode(', ', $unnamed));

        foreach (array_keys(self::CHECKED_ELSEWHERE) as $name) {
            $this->assertArrayHasKey($name, $this->apiRoutes(), "{$name} is explained in CHECKED_ELSEWHERE but no longer exists.");
        }
    }

    public function test_the_signed_file_link_refuses_a_missing_or_wrong_signature(): void
    {
        $this->get('/api/v1/files/1')->assertStatus(403);
        $this->get('/api/v1/files/1?expires=99999999999&signature=abc')->assertStatus(403);
    }
}
