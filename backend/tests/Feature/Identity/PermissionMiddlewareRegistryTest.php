<?php

declare(strict_types=1);

namespace Tests\Feature\Identity;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class PermissionMiddlewareRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_permission_middleware_key_is_registered(): void
    {
        $keys = [];

        foreach (Route::getRoutes()->getRoutes() as $route) {
            foreach ($route->gatherMiddleware() as $middleware) {
                if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                    $keys[] = substr($middleware, strlen('permission:'));
                }
            }
        }

        $keys = array_values(array_unique($keys));
        sort($keys);

        self::assertNotEmpty($keys, 'Expected permission-protected API routes to be registered.');

        $missing = array_values(array_filter(
            $keys,
            static fn (string $key): bool => ! DB::table('identity_permissions')->where('key', $key)->exists(),
        ));

        self::assertSame([], $missing, 'Every permission middleware key must exist in identity_permissions.');
    }
}
