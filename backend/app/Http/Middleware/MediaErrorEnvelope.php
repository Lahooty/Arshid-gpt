<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

final class MediaErrorEnvelope
{
    public function handle(Request $request, Closure $next): mixed
    {
        try {
            return $next($request);
        } catch (ValidationException $exception) {
            return $this->response(
                'MEDIA_VALIDATION_FAILED',
                'اطلاعات ارسال‌شده معتبر نیست.',
                422,
                ['fields' => $exception->errors()],
                $request,
            );
        } catch (AuthorizationException $exception) {
            return $this->response('MEDIA_PERMISSION_DENIED', 'شما اجازه انجام این عملیات را ندارید.', 403, [], $request);
        } catch (ModelNotFoundException $exception) {
            return $this->response('MEDIA_RESOURCE_NOT_FOUND', 'مورد درخواستی پیدا نشد.', 404, [], $request);
        } catch (HttpExceptionInterface $exception) {
            [$code, $message] = match ($exception->getStatusCode()) {
                401 => ['AUTHENTICATION_REQUIRED', 'برای انجام این عملیات باید وارد حساب کاربری شوید.'],
                403 => ['MEDIA_PERMISSION_DENIED', 'شما اجازه انجام این عملیات را ندارید.'],
                404 => ['MEDIA_RESOURCE_NOT_FOUND', 'مورد درخواستی پیدا نشد.'],
                409 => ['MEDIA_OPERATION_CONFLICT', 'این عملیات با وضعیت فعلی فایل سازگار نیست.'],
                429 => ['MEDIA_RATE_LIMITED', 'تعداد درخواست‌ها بیش از حد مجاز است؛ کمی بعد دوباره تلاش کنید.'],
                default => ['MEDIA_HTTP_ERROR', 'انجام درخواست با مشکل مواجه شد.'],
            };

            return $this->response($code, $message, $exception->getStatusCode(), [], $request);
        } catch (Throwable $exception) {
            Log::error('Media API request failed unexpectedly.', [
                'request_id' => $request->attributes->get('request_id'),
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return $this->response(
                'MEDIA_SERVER_ERROR',
                'عملیات انجام نشد؛ شناسه پیگیری را بررسی کنید.',
                500,
                [],
                $request,
            );
        }
    }

    /** @param array<string, mixed> $details */
    private function response(
        string $code,
        string $message,
        int $status,
        array $details,
        Request $request,
    ): JsonResponse {
        return response()->json([
            'error' => [
                'code' => $code,
                'message' => $message,
                'request_id' => $request->attributes->get('request_id'),
                ...$details,
            ],
        ], $status);
    }
}
