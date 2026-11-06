<?php

declare(strict_types=1);

namespace Tests\Feature\Http;

use App\Http\Middleware\NormalizeGlobalInput;
use Illuminate\Http\Request;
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
            ['name' => 'کد ۱۲۳', 'nested' => ['amount' => '٠٩٨٧']],
        );

        $response = app(NormalizeGlobalInput::class)->handle(
            $request,
            static fn (Request $request): Response => new Response(json_encode([
                'input' => $request->all(),
                'query' => $request->query->all(),
            ], JSON_THROW_ON_ERROR)),
        );

        self::assertSame(
            ['input' => ['name' => 'کد 123', 'nested' => ['amount' => '0987'], 'filter' => '123'], 'query' => ['filter' => '123']],
            json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR),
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
}
