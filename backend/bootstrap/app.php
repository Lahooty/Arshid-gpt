<?php

declare(strict_types=1);

use App\Http\Middleware\AssignRequestId;
use App\Support\Exceptions\ConflictException;
use App\Support\Exceptions\ResourceNotFoundException;
use App\Support\Http\ErrorCode;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Throwable;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(AssignRequestId::class);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Throwable $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $status = 500;
            $code = ErrorCode::InternalError;
            $message = 'An unexpected error occurred.';
            $details = null;

            if ($exception instanceof ValidationException) {
                $status = 422;
                $code = ErrorCode::ValidationFailed;
                $message = 'The given data was invalid.';
                $details = ['fields' => $exception->errors()];
            } elseif (
                $exception instanceof AuthenticationException
                || $exception instanceof UnauthorizedHttpException
            ) {
                $status = 401;
                $code = ErrorCode::AuthenticationRequired;
                $message = 'Authentication is required.';
            } elseif ($exception instanceof AuthorizationException) {
                $status = 403;
                $code = ErrorCode::AccessDenied;
                $message = 'You do not have permission to perform this action.';
            } elseif ($exception instanceof ResourceNotFoundException) {
                $status = 404;
                $code = ErrorCode::ResourceNotFound;
                $message = 'The requested resource was not found.';
            } elseif ($exception instanceof ConflictException) {
                $status = 409;
                $code = ErrorCode::Conflict;
                $message = 'The request conflicts with the current resource state.';
            } elseif ($exception instanceof MethodNotAllowedHttpException) {
                $status = 405;
                $code = ErrorCode::MethodNotAllowed;
                $message = 'The requested method is not allowed.';
            } elseif ($exception instanceof NotFoundHttpException) {
                $status = 404;
                $code = ErrorCode::ResourceNotFound;
                $message = 'The requested resource was not found.';
            } elseif ($exception instanceof HttpExceptionInterface) {
                $status = $exception->getStatusCode();

                [$code, $message] = match ($status) {
                    400 => [ErrorCode::BadRequest, 'The request is invalid.'],
                    403 => [ErrorCode::AccessDenied, 'You do not have permission to perform this action.'],
                    404 => [ErrorCode::ResourceNotFound, 'The requested resource was not found.'],
                    409 => [ErrorCode::Conflict, 'The request conflicts with the current resource state.'],
                    429 => [ErrorCode::RateLimited, 'Too many requests. Please try again later.'],
                    503 => [ErrorCode::ServiceUnavailable, 'The service is temporarily unavailable.'],
                    default => [$code, $message],
                };
            }

            return response()->json(array_filter([
                'error' => array_filter([
                    'code' => $code->value,
                    'message' => $message,
                    'request_id' => $request->attributes->get('request_id'),
                    'details' => $details,
                ], static fn (mixed $value): bool => $value !== null),
            ]), $status);
        });
    })->create();
