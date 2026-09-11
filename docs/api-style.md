# API Style

Conventions for the HTTP APIs exposed by the Laravel backend to the React admin and the Next.js public web.

## 1. General

- **Transport:** JSON over HTTPS. UTF-8. Request/response bodies are JSON objects.
- **Base path:** `/api/v1/...`. Versioning is URL-based; breaking changes require a new version.
- **Auth:** token-based (exact scheme specified when Identity is implemented); every request is authenticated and tenant-context is derived from the authenticated membership — never from client input (rules 8–9).
- **Content type:** `Content-Type: application/json` required on mutating requests.

## 2. Resources and naming

- Nouns, plural, kebab-case: `/api/v1/orders`, `/api/v1/content-pieces`.
- Nesting is limited to one level for ownership clarity: `/api/v1/orders/{id}/lines`.
- IDs are opaque strings (UUID/ULID recommended); no sequential-introspectable ids in public APIs.
- Filtering/pagination via query params: `?page=`, `?per_page=` (capped), `?filter[status]=confirmed`, `?sort=-created_at`.

## 3. Request/response conventions

- Field names: `camelCase` or `snake_case` — pick one per surface and document it; default is `snake_case` to match the backend.
- Date/time: ISO 8601 UTC.
- Money: integer minor units + currency code (`{ "amount": 1299, "currency": "USD" }`), never floats.
- Enums: lowercase strings.

## 4. Error format

Errors use a consistent envelope, aligned with RFC 7807 `application/problem+json` semantics:

```json
{
  "type": "https://arshida.dev/errors/validation-failed",
  "title": "Validation failed",
  "status": 422,
  "detail": "One or more fields are invalid.",
  "errors": { "email": ["The email field is required."] },
  "trace_id": "01J..."
}
```

- `400` malformed request · `401` unauthenticated · `403` unauthorized/forbidden (incl. cross-tenant attempts — same response as missing, to avoid existence leaks) · `404` not found · `409` state conflict · `422` validation · `500` server error (never leak internals).
- Every error response carries a `trace_id`.

## 5. Idempotency and safety

- Mutations that create resources accept an `Idempotency-Key` header; retries with the same key return the original result.
- Consumers of events/ APIs must tolerate at-least-once delivery (outbox) — see `architecture.md`.

## 6. AI-facing surface

- The AI Copilot does not get a separate "god" API. It invokes the same versioned application contracts through permission-gated tools (rules 12–14).
- No endpoint accepts arbitrary SQL or raw query descriptors.

## 7. Contract discipline

- Public application contracts between bounded contexts are versioned together with the provider; breaking changes require review and, when applicable, an ADR.
- Public-web read models (for Next.js) are separate from admin command APIs; read models may be denormalized projections fed by events.
