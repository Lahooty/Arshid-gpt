# Error Handling Contract

Arshida uses one stable error contract across HTTP consumers. Internal exception messages, stack traces, SQL errors, credentials, and infrastructure details are never exposed to clients.

## Response contract

{
  "error": {
    "code": "RESOURCE_NOT_FOUND",
    "message": "The requested resource was not found.",
    "request_id": "uuid",
    "details": {}
  }
}

details is optional and reserved for safe, structured client data. Validation errors use details.fields keyed by input field. request_id is also returned as X-Request-ID.

## Error matrix

| Condition | HTTP | Code | Client message |
| --- | ---: | --- | --- |
| --- | ---: | --- | --- |
| Invalid request | 400 | BAD_REQUEST | The request is invalid. |
| Authentication required | 401 | AUTHENTICATION_REQUIRED | Authentication is required. |
| Access denied | 403 | ACCESS_DENIED | You do not have permission to perform this action. |
| Resource not found | 404 | RESOURCE_NOT_FOUND | The requested resource was not found. |
| Content not found | 404 | CONTENT_NOT_FOUND | The requested content was not found. |
| Validation failed | 422 | VALIDATION_FAILED | The given data was invalid. |
| Conflict | 409 | CONFLICT | The request conflicts with the current resource state. |
| Rate limited | 429 | RATE_LIMITED | Too many requests. Please try again later. |
| Method not allowed | 405 | METHOD_NOT_ALLOWED | The requested method is not allowed. |
| Internal failure | 500 | INTERNAL_ERROR | An unexpected error occurred. |
| Service unavailable | 503 | SERVICE_UNAVAILABLE | The service is temporarily unavailable. |

Redirects are not errors: canonical URL changes use HTTP 301 and remain governed by the URL/redirect contract.

## Rules

- Domain/application exceptions are mapped at the HTTP boundary.
- Clients consume stable error codes, not exception class names.
- User-facing messages are safe and independent from internal exception text.
- Validation details may identify fields and safe validation messages only.
- Every handled JSON/API error carries a request ID for support and log correlation.
- HTML/public error pages remain a presentation concern and consume the same semantic error categories.
