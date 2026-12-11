# ADR 0006 — Admin Frontend Foundation

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

The Admin UI is a React + TypeScript SPA consuming the backend JSON API. We needed to fix the build tooling and data-fetching approach — and explicitly decide against framework-heavy admin generators.

## Decision

The Admin application uses:

- **React + TypeScript** with **Vite** as the build tool.
- **TanStack Query** for server-state/data fetching (caching, invalidation, retries).
- **React Admin will NOT be used** as the foundation of the product.
- Client-side state management beyond server state stays **minimal** and is introduced only where a concrete UI requirement needs it (no speculative global state store).

## Consequences

- Full control over UX, permission-driven UI, and domain-shaped screens instead of CRUD-generator constraints.
- Data-fetching semantics are consistent from day one (TanStack Query patterns).
- Do not implement the frontend yet; this ADR fixes decisions for Phase 0 scaffolding.
