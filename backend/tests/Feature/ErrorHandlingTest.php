<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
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

    public function test_internal_errors_do_not_expose_exception_details(): void
    {
        Route::get('/test-internal-error', static function (): never {
            throw new \RuntimeException('database password must never be exposed');
        });

        $response = $this->getJson('/test-internal-error');

        $response
            ->assertStatus(500)
            ->assertHeader('X-Request-ID')
            ->assertJsonPath('error.code', 'INTERNAL_ERROR')
            ->assertJsonPath('error.message', 'An unexpected error occurred.')
            ->assertJsonMissing(['message' => 'database password must never be exposed'])
            ->assertJsonStructure(['error' => ['code', 'message', 'request_id']]);
    }
}