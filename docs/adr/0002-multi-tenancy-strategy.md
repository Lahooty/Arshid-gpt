# ADR 0002 — Multi-Tenancy Strategy

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

Arshida is multi-tenant from day one (rules 8–9). Tenant isolation is mandatory, and tenant identity must come from authenticated membership, never from client-controlled input. Candidate strategies ranged from fully shared schema with application-level scoping, to PostgreSQL Row Level Security (RLS), to schema-per-tenant or database-per-tenant.

## Decision

For V1, use a **shared PostgreSQL database** with **application-level tenancy**:

- Every tenant-owned table carries a `tenant_id` column.
- The active tenant is derived from the **authenticated membership/context** and bound at the application layer.
- Tenant identity **MUST NOT** come from client-controlled input (headers, body, route parameters).
- Tenant scoping is applied automatically at the application/repository boundaries.
- Composite indexes/constraints include `tenant_id` where appropriate.
- Cross-tenant isolation is covered by **mandatory automated tests** for every tenant-owned operation; cross-tenant attempts must be indistinguishable from not-found/forbidden.

**PostgreSQL RLS is a future hardening / defense-in-depth option, not a V1 dependency.** Revisit when threat-model or compliance needs justify it.

## Consequences

- Single database keeps V1 operational cost low and migrations simple.
- Correctness depends on discipline and tests (scoping must never be bypassed); architecture tests and isolation tests are first-class citizens of CI.
- Moving to RLS or stronger isolation later is additive and does not change the domain model.
