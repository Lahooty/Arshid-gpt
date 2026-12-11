<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class NormalizeGlobalInput
{
    /**
     * Unicode decimal digit blocks, represented by the code point of each zero.
     *
     * @var list<int>
     */
    private const DECIMAL_ZERO_CODE_POINTS = [
        0x0030, 0x0660, 0x06F0, 0x07C0, 0x0966, 0x09E6, 0x0A66, 0x0AE6,
        0x0B66, 0x0BE6, 0x0C66, 0x0CE6, 0x0D66, 0x0DE6, 0x0E50, 0x0ED0,
        0x0F20, 0x1040, 0x1090, 0x10D40, 0x17E0, 0x1810, 0x1946, 0x19D0, 0x1A80,
        0x1A90, 0x1B50, 0x1BB0, 0x1C40, 0x1C50, 0xA620, 0xA8D0, 0xA900,
        0xA9D0, 0xA9F0, 0xAA50, 0xABF0, 0xFF10, 0x104A0, 0x10D30, 0x11066,
        0x110F0, 0x11136, 0x111D0, 0x112F0, 0x11450, 0x114D0, 0x11650, 0x116C0,
        0x11730, 0x118E0, 0x11950, 0x11C50, 0x11D50, 0x11DA0, 0x11DE0, 0x11F50, 0x16A60, 0x16AC0,
        0x16B50, 0x16DA0, 0x1D7CE, 0x1D7D8, 0x1D7E2, 0x1D7EC, 0x1D7F6, 0x1E140, 0x1E2F0, 0x1E4F0, 0x1E950, 0x1FBF0,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $this->normalizePath($request);

        $input = $request->isJson()
            ? $request->json()->all()
            : $request->request->all();

        $this->assertEnglishPasswords($input);
        $normalizedInput = $this->normalizeArray($input);

        if ($request->isJson()) {
            $request->json()->replace($normalizedInput);
        } else {
            $request->request->replace($normalizedInput);
        }

        $this->assertEnglishPasswords($request->query->all());
        $query = $this->normalizeArray($request->query->all());
        $request->query->replace($query);

        return $next($request);
    }

    private function normalizePath(Request $request): void
    {
        $requestUri = (string) $request->server->get('REQUEST_URI', '/');
        $path = parse_url($requestUri, PHP_URL_PATH);

        if (! is_string($path)) {
            return;
        }

        $normalizedPath = preg_replace_callback(
            '/(?:%[0-9A-Fa-f]{2})+/',
            function (array $matches): string {
                $decoded = rawurldecode($matches[0]);
                $normalized = $this->normalizeDigits($decoded);

                return $normalized === $decoded ? $matches[0] : rawurlencode($normalized);
            },
            $path,
        ) ?? $path;
        $normalizedPath = $this->normalizeDigits($normalizedPath);

        if ($normalizedPath === $path) {
            return;
        }

        $query = parse_url($requestUri, PHP_URL_QUERY);
        $request->server->set(
            'REQUEST_URI',
            $normalizedPath.($query === null ? '' : '?'.$query),
        );
        $request->server->set('PATH_INFO', $normalizedPath);
    }

    /**
     * @param array<array-key, mixed> $values
     * @return array<array-key, mixed>
     */
    private function normalizeArray(array $values): array
    {
        $normalized = [];

        foreach ($values as $key => $value) {
            $normalizedKey = is_string($key) ? $this->normalizeDigits($key) : $key;
            if (array_key_exists($normalizedKey, $normalized)) {
                throw ValidationException::withMessages([
                    'input' => ['دو یا چند نام فیلد پس از یکسان‌سازی ارقام به یک کلید تبدیل می‌شوند.'],
                ]);
            }

            $normalized[$normalizedKey] = match (true) {
                is_string($value) => $this->isPasswordField((string) $key) ? $value : $this->normalizeDigits($value),
                is_array($value) => $this->normalizeArray($value),
                default => $value,
            };
        }

        return $normalized;
    }

    /**
     * @param array<array-key, mixed> $values
     */
    private function assertEnglishPasswords(array $values, string $prefix = ''): void
    {
        foreach ($values as $key => $value) {
            $field = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if ($this->isPasswordField((string) $key) && (! is_string($value) || preg_match('/^[\x21-\x7E]+$/D', $value) !== 1)) {
                throw ValidationException::withMessages([
                    $field => ['رمز عبور فقط باید با حروف، اعداد و نشانه‌های انگلیسی وارد شود.'],
                ]);
            }

            if (is_array($value)) {
                $this->assertEnglishPasswords($value, $field);
            }
        }
    }

    private function isPasswordField(string $key): bool
    {
        return in_array(
            strtolower(str_replace(['_', '-'], '', $key)),
            [
                'password',
                'passwordconfirmation',
                'passwordconfirm',
                'confirmpassword',
                'currentpassword',
                'currentpasswordconfirmation',
                'newpassword',
                'newpasswordconfirmation',
                'oldpassword',
                'oldpasswordconfirmation',
            ],
            true,
        );
    }

    private function normalizeDigits(string $value): string
    {
        return preg_replace_callback(
            '/[\p{Nd}\x{10D40}-\x{10D49}\x{11DE0}-\x{11DE9}\x{16DA0}-\x{16DA9}]/u',
            static function (array $matches): string {
                $codePoint = mb_ord($matches[0], 'UTF-8');

                foreach (self::DECIMAL_ZERO_CODE_POINTS as $zero) {
                    if ($codePoint >= $zero && $codePoint <= $zero + 9) {
                        return (string) ($codePoint - $zero);
                    }
                }

                return $matches[0];
            },
            $value,
        ) ?? $value;
    }
}
