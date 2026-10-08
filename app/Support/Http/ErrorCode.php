<?php

declare(strict_types=1);

namespace App\Support\Http;

enum ErrorCode: string
{
    case BadRequest = 'BAD_REQUEST';
    case AuthenticationRequired = 'AUTHENTICATION_REQUIRED';
    case AccessDenied = 'ACCESS_DENIED';
    case ResourceNotFound = 'RESOURCE_NOT_FOUND';
    case ContentNotFound = 'CONTENT_NOT_FOUND';
    case ValidationFailed = 'VALIDATION_FAILED';
    case Conflict = 'CONFLICT';
    case RateLimited = 'RATE_LIMITED';
    case MethodNotAllowed = 'METHOD_NOT_ALLOWED';
    case InternalError = 'INTERNAL_ERROR';
    case ServiceUnavailable = 'SERVICE_UNAVAILABLE';
}
