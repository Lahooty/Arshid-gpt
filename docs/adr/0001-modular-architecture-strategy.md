# ADR 0001 — Modular Architecture Strategy

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

Arshida is a business operating system with exactly 22 bounded contexts. The canonical inventory is maintained in `MASTER_CONTEXT.md` §4 (ADR 0011); Website Builder is one of those 22 contexts, independent from Content. Platform Infrastructure is cross-cutting infrastructure, not a bounded context. V1 must be a modular monolith (rule 20) with strict module boundaries: no cross-context database access, no cross-context joins, and integration only through public application contracts and domain events (rules 3–5).

We needed to choose a mechanism for physically structuring modules inside the Laravel application: a third-party module package (`nwidart/laravel-modules`) or a custom convention enforced by the project itself.

## Decision

Use a **custom modular architecture** inside the Laravel application:

- One directory per bounded context under the backend application, each with its own Domain / Application / Infrastructure layers.
- Boundaries enforced by **project conventions plus automated architecture tests** (e.g., dependency rules that forbid imports of another module's internals).
- We will **not** introduce `nwidart/laravel-modules` unless a future, concrete requirement demonstrates it is necessary.

Rationale: explicit bounded-context boundaries are a design concern, not a framework feature. Avoiding the package keeps the module model free of unnecessary framework coupling and keeps full control over conventions, testing, and migration layout.

## Consequences

- Module boundaries are a shared responsibility: code review + architecture tests, not package enforcement.
- The team must write and maintain architecture tests early (Phase 0) so boundaries do not decay.
- If module management later becomes operationally painful, revisiting this ADR is cheaper than unwinding a package dependency.
