<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Exceptions\ConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Tests\TestCase;

final class ErrorHandlingTest extends TestCase
{
    public function test_not_found_uses_the_standard_json_error_contract(): void
    {
        $response = $this->withHeader('X-Tenant-ID', 'test-tenant')->getJson('/this-route-does-not-exist');

        $response
            ->assertStatus(404)
            ->assertHeader('X-Request-ID')
            ->assertJsonPath('error.code', 'RESOURCE_NOT_FOUND')
            ->assertJsonPath('error.message', 'The requested resource was not found.')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
    }

    public function test_validation_errors_include_field_details(): void
    {
        Route::post('/test-validation-error', static function (): never {
            throw ValidationException::withMessages([
                'title' => ['The title field is required.'],
            ]);
        });

        $response = $this->postJson('/test-validation-error');

        $response
            ->assertStatus(422)
            ->assertHeader('X-Request-ID')
            ->assertJsonPath('error.code', 'VALIDATION_FAILED')
            ->assertJsonPath('error.message', 'The given data was invalid.')
            ->assertJsonPath('error.details.fields.title.0', 'The title field is required.')
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id', 'details']]);
    }

    public function test_standard_status_mappings_are_stable(): void
    {
        $cases = [
            [
                '/test-400',
                static fn (): never => throw new BadRequestHttpException('internal detail'),
                400,
                'BAD_REQUEST',
            ],
            [
                '/test-401',
                static fn (): never => throw new AuthenticationException,
                401,
                'AUTHENTICATION_REQUIRED',
            ],
            [
                '/test-403',
                static fn (): never => throw new AuthorizationException,
                403,
                'ACCESS_DENIED',
            ],
            [
                '/test-409',
                static fn (): never => throw new ConflictException('internal detail'),
                409,
                'CONFLICT',
            ],
        ];

        foreach ($cases as [$path, $handler, $status, $code]) {
            Route::get($path, $handler);

            $response = $this->getJson($path);

            $response
                ->assertStatus($status)
                ->assertHeader('X-Request-ID')
                ->assertJsonPath('error.code', $code)
                ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
        }
    }

    public function test_internal_errors_do_not_expose_exception_details(): void
    {
        Route::get('/test-internal-error', static function (): never {
            throw new \RuntimeException('database password must never be exposed');
        });

        $response = $this->getJson('/test-internal-error');

        self::assertSame(500, $response->status(), json_encode($response->json(), JSON_THROW_ON_ERROR));

        $response
            ->assertStatus(500)
            ->assertHeader('X-Request-ID')
            ->assertJsonPath('error.code', 'INTERNAL_ERROR')
            ->assertJsonPath('error.message', 'An unexpected error occurred.')
            ->assertJsonMissing(['message' => 'database password must never be exposed'])
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
    }
}
