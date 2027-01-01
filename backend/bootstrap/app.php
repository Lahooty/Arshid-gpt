<?php

declare(strict_types=1);

use App\Console\Commands\DispatchDueAutomationCampaignRuns;
use App\Console\Commands\RegenerateMediaDerivativesCommand;
use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\BlockSiteDuringTypeMigration;
use App\Http\Middleware\EnsureMediaLibraryPermission;
use App\Http\Middleware\EnsurePermission;
use App\Http\Middleware\NormalizeGlobalInput;
use App\Support\Exceptions\ConflictException;
use App\Support\Exceptions\ResourceNotFoundException;
use App\Support\Http\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Url\Infrastructure\Http\Middleware\ResolveCanonicalUrlBeforeRouting;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([DispatchDueAutomationCampaignRuns::class, RegenerateMediaDerivativesCommand::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssignRequestId::class);
        $middleware->append(NormalizeGlobalInput::class);
        $middleware->append(ResolveCanonicalUrlBeforeRouting::class);
        $middleware->append(BlockSiteDuringTypeMigration::class);
        $middleware->alias([
            'permission' => EnsurePermission::class,
            'media_permission' => EnsureMediaLibraryPermission::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $render = static function (
            Request $request,
            string $code,
            string $message,
            int $status,
            ?array $details = null,
        ): ?Response {
            if ($request->is('api/*') === false && $request->expectsJson() === false) {
                return null;
            }

            return response()->json([
                'error' => array_filter([
                    'code' => $code,
                    'message' => $message,
                    'request_id' => $request->attributes->get('request_id'),
                    'details' => $details,
                ], static fn (mixed $value): bool => $value !== null),
            ], $status);
        };

        $renderMedia = static function (
            Request $request,
            string $code,
            string $message,
            int $status,
            array $details = [],
        ): ?Response {
            if (! $request->is('api/v1/media/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $code,
                    'message' => $message,
                    'request_id' => $request->attributes->get('request_id'),
                    ...$details,
                ],
            ], $status);
        };

        $exceptions->render(function (ValidationException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_VALIDATION_FAILED', 'اطلاعات ارسال‌شده معتبر نیست.', 422, ['fields' => $exception->errors()])
                ?? $render($request, ErrorCode::ValidationFailed->value, 'The given data was invalid.', 422, ['fields' => $exception->errors()]);
        });

        $exceptions->render(function (AuthenticationException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'AUTHENTICATION_REQUIRED', 'برای انجام این عملیات باید وارد حساب کاربری شوید.', 401)
                ?? $render($request, ErrorCode::AuthenticationRequired->value, 'Authentication is required.', 401);
        });

        $exceptions->render(function (UnauthorizedHttpException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'AUTHENTICATION_REQUIRED', 'برای انجام این عملیات باید وارد حساب کاربری شوید.', 401)
                ?? $render($request, ErrorCode::AuthenticationRequired->value, 'Authentication is required.', 401);
        });

        $exceptions->render(function (AuthorizationException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_PERMISSION_DENIED', 'شما اجازه انجام این عملیات را ندارید.', 403)
                ?? $render($request, ErrorCode::AccessDenied->value, 'You do not have permission to perform this action.', 403);
        });

        $exceptions->render(function (ResourceNotFoundException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_RESOURCE_NOT_FOUND', 'مورد درخواستی پیدا نشد.', 404)
                ?? $render($request, ErrorCode::ResourceNotFound->value, 'The requested resource was not found.', 404);
        });

        $exceptions->render(function (ConflictException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_OPERATION_CONFLICT', 'این عملیات با وضعیت فعلی فایل سازگار نیست.', 409)
                ?? $render($request, ErrorCode::Conflict->value, 'The request conflicts with the current resource state.', 409);
        });

        $exceptions->render(function (MethodNotAllowedHttpException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_METHOD_NOT_ALLOWED', 'روش ارسال درخواست برای این مسیر مجاز نیست.', 405)
                ?? $render($request, ErrorCode::MethodNotAllowed->value, 'The requested method is not allowed.', 405);
        });

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_RESOURCE_NOT_FOUND', 'مورد درخواستی پیدا نشد.', 404)
                ?? $render($request, ErrorCode::ResourceNotFound->value, 'The requested resource was not found.', 404);
        });

        $exceptions->render(function (HttpExceptionInterface $exception, Request $request) use ($render, $renderMedia): ?Response {
            [$mediaCode, $mediaMessage] = match ($exception->getStatusCode()) {
                401 => ['AUTHENTICATION_REQUIRED', 'برای انجام این عملیات باید وارد حساب کاربری شوید.'],
                403 => ['MEDIA_PERMISSION_DENIED', 'شما اجازه انجام این عملیات را ندارید.'],
                404 => ['MEDIA_RESOURCE_NOT_FOUND', 'مورد درخواستی پیدا نشد.'],
                405 => ['MEDIA_METHOD_NOT_ALLOWED', 'روش ارسال درخواست برای این مسیر مجاز نیست.'],
                409 => ['MEDIA_OPERATION_CONFLICT', 'این عملیات با وضعیت فعلی فایل سازگار نیست.'],
                429 => ['MEDIA_RATE_LIMITED', 'تعداد درخواست‌ها بیش از حد مجاز است؛ کمی بعد دوباره تلاش کنید.'],
                default => ['MEDIA_HTTP_ERROR', 'انجام درخواست با مشکل مواجه شد.'],
            };
            if ($mediaResponse = $renderMedia($request, $mediaCode, $mediaMessage, $exception->getStatusCode())) {
                return $mediaResponse;
            }

            [$code, $message] = match ($exception->getStatusCode()) {
                400 => [ErrorCode::BadRequest->value, 'The request is invalid.'],
                401 => [ErrorCode::AuthenticationRequired->value, 'Authentication is required.'],
                403 => [ErrorCode::AccessDenied->value, 'You do not have permission to perform this action.'],
                404 => [ErrorCode::ResourceNotFound->value, 'The requested resource was not found.'],
                405 => [ErrorCode::MethodNotAllowed->value, 'The requested method is not allowed.'],
                409 => [ErrorCode::Conflict->value, 'The request conflicts with the current resource state.'],
                429 => [ErrorCode::RateLimited->value, 'Too many requests. Please try again later.'],
                503 => [ErrorCode::ServiceUnavailable->value, 'The service is temporarily unavailable.'],
                default => [ErrorCode::InternalError->value, 'An unexpected error occurred.'],
            };

            return $render($request, $code, $message, $exception->getStatusCode());
        });

        $exceptions->render(function (Throwable $exception, Request $request) use ($render, $renderMedia): ?Response {
            return $renderMedia($request, 'MEDIA_SERVER_ERROR', 'عملیات انجام نشد؛ شناسه پیگیری را بررسی کنید.', 500)
                ?? $render($request, ErrorCode::InternalError->value, 'An unexpected error occurred.', 500);
        });
    })->create();
