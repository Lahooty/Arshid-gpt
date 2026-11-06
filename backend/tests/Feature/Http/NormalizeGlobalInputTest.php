<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\NormalizeGlobalInput;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

final class NormalizeGlobalInputTest extends TestCase
{
    public function test_normalizes_persian_arabic_and_ascii_digits_across_nested_input_and_query(): void
    {
        $request = Request::create(
            '/test?filter=%D9%A1%D9%A2%D9%A3',
            'POST',
            ['name' => 'کد ۱۲۳', 'nested' => ['amount' => '٠٩٨٧', 'math' => '𝟘𝟙𝟚𝟛', 'new_scripts' => '𐵀𐵁𑷠𑷡𖶠𖶡']],
        );

        $response = app(NormalizeGlobalInput::class)->handle(
            $request,
            static fn (Request $request): Response => new Response(json_encode([
                'input' => $request->all(),
                'query' => $request->query->all(),
            ], JSON_THROW_ON_ERROR)),
        );

        self::assertSame(
            ['input' => ['name' => 'کد 123', 'nested' => ['amount' => '0987', 'math' => '0123', 'new_scripts' => '010101'], 'filter' => '123'], 'query' => ['filter' => '123']],
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function test_normalizes_encoded_digits_in_request_path_before_routing(): void
    {
        $request = Request::create('/identity/users/%DB%B1%DB%B2');

        app(NormalizeGlobalInput::class)->handle(
            $request,
            static function (Request $request): Response {
                self::assertSame('/identity/users/12', $request->getPathInfo());

                return new Response;
            },
        );
    }

    public function test_rejects_non_ascii_password_in_regular_form_input(): void
    {
        $request = Request::create('/test', 'POST', ['password' => 'Pass۱۲۳!']);

        try {
            app(NormalizeGlobalInput::class)->handle($request, static fn (): Response => new Response);
            self::fail('A localized password must be rejected before reaching the controller.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('password', $exception->errors());
        }
    }

    public function test_rejects_non_ascii_password_in_json_input_without_rewriting_it(): void
    {
        $request = Request::create(
            '/test',
            'POST',
            server: ['CONTENT_TYPE' => 'application/json'],
            content: json_encode(['password' => 'Pass١٢٣!'], JSON_THROW_ON_ERROR),
        );

        try {
            app(NormalizeGlobalInput::class)->handle($request, static fn (): Response => new Response);
            self::fail('A localized password must be rejected before reaching the controller.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('password', $exception->errors());
        }
    }

    public function test_preserves_valid_ascii_password_while_normalizing_other_fields(): void
    {
        $request = Request::create('/test', 'POST', [
            'name' => 'کاربر ۱۲۳',
            'password' => 'Pass123!@#',
        ]);

        app(NormalizeGlobalInput::class)->handle(
            $request,
            static function (Request $request): Response {
                self::assertSame('کاربر 123', $request->input('name'));
                self::assertSame('Pass123!@#', $request->input('password'));

                return new Response;
            },
        );
    }

    public function test_normalizes_multipart_text_fields_without_mutating_uploaded_files(): void
    {
        $file = UploadedFile::fake()->create('document.txt', 2, 'text/plain');
        $request = Request::create('/test', 'POST', [
            'phone' => '۰۹۱۲٣٤',
            'description' => 'شماره ۱۲۳',
            'password' => 'Pass123!',
        ], files: ['attachment' => $file]);

        app(NormalizeGlobalInput::class)->handle(
            $request,
            static function (Request $request) use ($file): Response {
                self::assertSame('091234', $request->input('phone'));
                self::assertSame('شماره 123', $request->input('description'));
                self::assertSame('Pass123!', $request->input('password'));
                self::assertSame($file, $request->file('attachment'));

                return new Response;
            },
        );
    }

    public function test_rejects_non_string_password_payloads(): void
    {
        $request = Request::create('/test', 'POST', ['password' => ['Pass123!']]);

        try {
            app(NormalizeGlobalInput::class)->handle($request, static fn (): Response => new Response);
            self::fail('A non-string password must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('password', $exception->errors());
        }
    }

    public function test_rejects_non_ascii_password_in_query_string(): void
    {
        $request = Request::create('/test?password=Pass%DB%B1%DB%B2%DB%B3%21');

        try {
            app(NormalizeGlobalInput::class)->handle($request, static fn (): Response => new Response);
            self::fail('A localized query password must be rejected.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('password', $exception->errors());
        }
    }

    public function test_rejects_keys_that_collide_after_digit_normalization(): void
    {
        $request = Request::create('/test', 'POST', [
            'code۱۲' => 'first',
            'code12' => 'second',
        ]);

        try {
            app(NormalizeGlobalInput::class)->handle($request, static fn (): Response => new Response);
            self::fail('Colliding normalized keys must not overwrite one another.');
        } catch (ValidationException $exception) {
            self::assertArrayHasKey('input', $exception->errors());
        }
    }
}
