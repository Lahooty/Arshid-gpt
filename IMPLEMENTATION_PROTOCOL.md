# IMPLEMENTATION_PROTOCOL.md — How Arshida Is Built

This protocol defines the workflow every implementation task must follow. It operationalizes the rules in `AGENTS.md`.

## 1. Canonical bounded-context inventory

Arshida has exactly 22 bounded contexts. Use the sole canonical inventory in `MASTER_CONTEXT.md` §4 (ADR 0011); this protocol does not maintain a second list. Website Builder is independent from Content. Platform Infrastructure is cross-cutting technical infrastructure, not a bounded context. Settings and URL remain unresolved supporting modules until their ownership audit is complete. Do not create, merge, or reclassify contexts without explicit Owner approval and an ADR.

## 2. Implementation workflow

1. **Context first.** Read `MASTER_CONTEXT.md`, this protocol, and the relevant `docs/` file before writing code.
2. **Vertical slices.** Work context-by-context, one slice at a time (rules 19–20). Never scaffold all bounded contexts in parallel.
3. **Application layer entry points.** Every use case is exposed through an application service (or command/handler) owned by its context. Controllers, console commands, queue jobs, and the AI agent all enter the domain through the same application layer.
4. **Contracts are public APIs.** Another context may only call your context through your published application contracts. Changing a contract is a breaking change requiring review and, when applicable, an ADR.
5. **Events carry facts.** Domain events state what happened (`OrderConfirmed`), never what should happen next. Reactions live in the owning context.
6. **Transactions.** State changes that publish events use the Transactional Outbox: domain state and `outbox_messages` rows are written in the same database transaction. A relay publishes them to the Event Bus.

## 3. Layering inside a module (backend)

```
Controller / Job / Console / AI Tool
        │
Application layer (services, DTOs, orchestration)
        │
Domain layer (entities, value objects, aggregates, domain services, domain events)
        │
Infrastructure (Eloquent models, mappers, repositories, Event Bus, Outbox)
```

- Controllers: validate, authorize, translate HTTP ↔ DTO, call application services, format responses. No business logic (rule 10).
- Repositories: persist and reconstitute aggregate roots (rule 6). No business decisions (rule 11).
- Eloquent models live in infrastructure and are never passed across context boundaries (rule 2).
- Cross-context access: application contracts and events only (rules 3–5). No shared tables, no joins (rules 3–4).

## 4. Account isolation and single-site scope in code

- Arshida V1 manages one website per deployment/account. Do not implement a site registry, multiple website records under one account, cross-site administration, or per-request switching among site databases.
- Within the single site's database, retained tenant-owned tables may carry `tenant_id` as an internal account/data-isolation boundary, with appropriate constraints and indexes. This is not a multi-site CMS mechanism.
- Tenant context is resolved from authenticated membership and bound into request/application context. Middleware and repository scoping enforce it.
- Client-supplied tenant identifiers are untrusted and must never drive data access on their own.
- Tests must include isolation cases: a user must never read or mutate data outside their authorized account scope.

## 5. AI integration rules

- The AI agent (Arshida Copilot) acts exclusively through registered, permission-gated tools that map to application contracts.
- Every AI action is authenticated, authorized, permission-checked, and written to an audit trail (AI context).
- No tool exposes raw SQL, table scans, connection strings, or unrestricted query surfaces (rules 13–14).
- AI-suggested migrations or destructive operations require human approval (rules 15–16).

## 6. Data and migrations

- Schema changes only via Laravel Migrations, committed with the code that needs them (rule 17).
- Migrations are reviewed for tenant scoping, constraints, indexes, and reversibility.
- Production database changes happen only through the application's migration path (rule 16). No console access to mutate production data.

## 7. Testing requirements

| Level | Scope | Location | Required for |
|---|---|---|---|
| Unit | Domain objects, value objects, domain services | Module-local (`backend/tests` / module boundary) | All domain logic |
| Feature / integration | Application contracts, HTTP endpoints, event dispatch, outbox | Module-local | All use cases |
| Cross-context contract | Provider/consumer contract tests for each public contract | Module-local (consumer side may live in root suite) | Every published contract |
| Tenant isolation | Cross-tenant access attempts | Module-local | Every tenant-owned endpoint/operation |
| Architecture / boundary | Module dependency rules (no cross-context imports) | Root `tests/` | Every module, in CI |
| Full integration / E2E | Concerns genuinely spanning modules; critical business flows | Root `tests/` | Roadmap-defined critical paths |

**Test organization (ADR 0005):** module-local tests prove module correctness and live with the module; root `tests/` is reserved for cross-cutting concerns that genuinely span modules. Module-scoped logic is never tested only from the root.

Rule 18 applies at all times: critical tests are never deleted, skipped, or weakened to make CI pass. A red critical test blocks the pipeline.

## 8. Git and CI discipline

- Small, focused commits; conventional commit messages (`feat:`, `fix:`, `refactor:`, `chore:`, `docs:`, `test:`).
- CI (GitHub Actions) runs lint, static analysis, unit + feature tests, and contract tests on every push.
- Deployment to production requires explicit human approval (rule 15).
- Any architectural decision that changes this protocol requires an ADR in `docs/adr/` using the template `NNNN-title.md` with Status / Context / Decision / Consequences.

## 9. Definition of done (recap)

Compliant with Section 2 of `AGENTS.md`; tested per Section 6 here; migrations included; docs/contracts updated; CI green.


## 10. Owner invariant and permission-complete feature delivery

Follow the mandatory Owner and permission rules in `AGENTS.md`. The first successful site-creation transaction records exactly one Owner in `accounts.owner_user_id`; no ordinary application action can transfer that ownership or promote another member into it. Actual Owner identity comes from the account record, never a role or privilege flag. The real Owner has full control regardless of role-level denies. Owner-class roles must not confer wildcard or explicit role grants to non-owners.

**Permission completeness is part of the definition of done for every feature.** In the same slice, register every stable permission key and resource/action metadata through a reversible migration, define defaults and delegation semantics, enforce permissions on the server for every operation, update the permission matrix/API contract, and add tests for owner, allowed member, denied member, and cross-tenant attempts. Use the central `identity_permissions` registry and shared assignment tables; do not make a separate SQL permission table per feature without a genuine domain-data reason. No feature is complete while its permission registry entries, enforcement, tests, or documentation are missing.
