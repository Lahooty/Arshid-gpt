# ADR 0005 — Test Organization

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

The repository root contains a `tests/` directory (from the original structure spec) while Laravel conventions place tests inside the application. We needed a clear rule for where each category of test lives to avoid duplication and drift.

## Decision

- **Module-local tests:** unit, feature, and integration tests live **inside the backend application at the module boundary** (`backend/tests/...` or the module-local equivalent), colocated with the code they verify.
- **Root-level `tests/`:** reserved exclusively for **cross-cutting concerns that genuinely span modules** — architecture/boundary tests (e.g., module dependency rules) and full integration suites that exercise multiple contexts together.

Module-scoped logic is never tested only from the root, and root tests never replace module-local coverage.

## Consequences

- Test location signals scope: module tests prove module correctness; root tests prove the whole still holds together.
- Architecture tests preventing cross-context imports live in root `tests/` and run in CI on every change.
