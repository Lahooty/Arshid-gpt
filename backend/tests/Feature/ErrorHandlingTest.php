<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Exceptions\ConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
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
        $request = Request::create('/api/error-contract', 'GET', server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $request->attributes->set('request_id', 'test-request-id');

        $cases = [
            [
                new BadRequestHttpException('internal detail'),
                400,
                'BAD_REQUEST',
            ],
            [
                new HttpException(401, 'internal detail'),
                401,
                'AUTHENTICATION_REQUIRED',
            ],
            [
                new AuthorizationException,
                403,
                'ACCESS_DENIED',
            ],
            [
                new ConflictException('internal detail'),
                409,
                'CONFLICT',
            ],
        ];

        $handler = $this->app->make(ExceptionHandler::class);

        foreach ($cases as [$exception, $status, $code]) {
            $response = $handler->render($request, $exception);

            self::assertSame($status, $response->getStatusCode());
            self::assertJson($response->getContent());

            $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

            self::assertSame($code, $payload['error']['code']);
            self::assertSame('test-request-id', $payload['error']['request_id']);
            self::assertArrayNotHasKey('details', $payload['error']);
        }
    }

    public function test_internal_errors_do_not_expose_exception_details(): void
    {
        $request = Request::create('/api/internal-error', 'GET', server: [
            'HTTP_ACCEPT' => 'application/json',
        ]);
        $request->attributes->set('request_id', 'test-request-id');

        $exception = new RuntimeException('database password must never be exposed');
        $handler = $this->app->make(ExceptionHandler::class);

        $response = $handler->render($request, $exception);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('test-request-id', $response->headers->get('X-Request-ID'));
        self::assertJson($response->getContent());

        $payload = json_decode($response->getContent(), true, 512, JSON_THROW_ON_ERROR);

        self::assertSame('INTERNAL_ERROR', $payload['error']['code']);
        self::assertSame('test-request-id', $payload['error']['request_id']);
        self::assertSame('An unexpected error occurred.', $payload['error']['message']);
        self::assertStringNotContainsString(
            'database password must never be exposed',
            $response->getContent(),
        );
    }
}
