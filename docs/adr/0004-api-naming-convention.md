# ADR 0004 — API Naming Convention

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

`docs/api-style.md` previously left field naming (`camelCase` vs `snake_case`) as an open choice. The backend is Laravel/PHP and PostgreSQL; consistency and least-surprise for API consumers argued for one convention across all surfaces.

## Decision

Finalize API field naming as **`snake_case`** across all JSON request/response bodies.

All existing API conventions are kept unchanged:

- Base path `/api/v1/...` with URL-based versioning.
- Plural, kebab-case resource names; max one nesting level.
- Opaque IDs (UUID/ULID recommended).
- Consistent error envelope (RFC 7807-aligned) with `trace_id`.
- `Idempotency-Key` support for appropriate mutations.
- Money as integer minor units + currency code — never floating point.
- Date/time as ISO 8601 UTC.

## Consequences

- One convention everywhere; matches PHP/PostgreSQL idioms and reduces mapping bugs.
- Frontend code must respect snake_case when serializing/deserializing rather than re-casing at the boundary.
