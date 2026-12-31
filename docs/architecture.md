# Architecture

Arshida is an AI-native business operating system built with Domain-Driven Design, an Event-Driven Architecture, and a Modular Monolith topology for V1. **Each Arshida installation creates and operates exactly one website with one independent database.** Multiple websites are separate installations, not tenants inside one installation. Runtime application code and the installation database do not use `tenant_id`, tenant resolution, tenant-scoped repositories, or membership-based site boundaries.

## 1. System overview

```
                    ┌────────────────────────────┐
                    │        Admin UI            │
                    │   React + TypeScript       │
                    └─────────────┬──────────────┘
                                  │ HTTPS / JSON
┌──────────────────────┐          │          ┌──────────────────────┐
│   Public Web (SSR)   │──────────┼──────────│   AI Copilot/Agent   │
│      Next.js         │          │          │ (permission-gated)   │
└──────────────────────┘          │          └──────────┬───────────┘
                                  ▼                     ▼
                    ┌─────────────────────────────────────────┐
                    │      Laravel 13 Modular Monolith        │
                    │                                         │
                    │  ┌─────────┐ ┌─────────┐ ┌───────────┐ │
                    │  │Identity │ │Commerce │ │Analytics  │ │
                    │  ├─────────┤ ├─────────┤ ├───────────┤ │
                    │  │Content  │ │Payment  │ │AI         │ │
                    │  ├─────────┤ ├─────────┤ ├───────────┤ │
                    │  │...all 22 bounded contexts...        │ │
                    │                                         │
                    │  Application contracts between contexts │
                    │  Domain events via Event Bus + Outbox   │
                    └───────┬──────────────┬──────────────────┘
                            ▼              ▼
                      ┌──────────┐  ┌──────────┐
                      │PostgreSQL│  │  Redis   │
                      └──────────┘  └──────────┘
```

## 1.1 Canonical bounded-context inventory

Arshida has exactly **22 bounded contexts**, in the canonical order maintained in `MASTER_CONTEXT.md` §4 and governed by ADR 0011. Website Builder is an independent context, separate from Content. **Platform Infrastructure is not a bounded context**; it supplies cross-cutting technical capabilities without owning domain data or business rules. Settings and URL remain unresolved supporting modules until their data and responsibility ownership is audited.

## 2. Modular monolith (V1)

One deployable, many modules. Each bounded context is a module with:

- **Domain layer** — aggregates, entities, value objects, domain services, domain events, invariants.
- **Application layer** — use-case services / command handlers, DTOs, transaction boundaries, outbox publication.
- **Infrastructure layer** — Eloquent persistence, mappers, repository implementations, Event Bus adapter.

Enforced boundaries (rules 3–5):

- No module imports another module's domain or infrastructure internals.
- No cross-context table access or joins.
- Inter-context communication: (a) calls to the providing context's application contracts; (b) domain events on the Event Bus.

Why a monolith: the domain is still being discovered. Boundaries are enforced by code organization and review, not by the network. If a split is ever justified, events and contracts already define the seams. Microservices are explicitly out of scope for V1 (rule 20).

## 3. Event-driven integration

- **Laravel Events** handle in-process dispatching.
- A **custom Event Bus abstraction** sits above Laravel's dispatcher so cross-context semantics (routing, serialization, middleware, retries) are explicit and testable.
- **Transactional Outbox:** inside the same database transaction as the state change, the application inserts rows into `outbox_messages` (payload, event type, occurred-at, correlation, causation, and trace metadata). Outbox identity, deduplication, ordering, delivery policy, and consumer receipts are installation-local and do not carry tenant identifiers. A relay process (Laravel Queue worker) reads pending rows and publishes to the Event Bus, marking them sent. Delivery is at-least-once; consumers must be idempotent.

`OutboxMessage` is infrastructure/integration persistence (rule 7): no business invariants, no aggregate root, no domain behavior.

## 4. Backend stack roles

| Component | Role |
|---|---|
| Laravel 13 (PHP 8.3–8.5) | HTTP, console, queue, scheduler, DI container |
| PostgreSQL | System of record for exactly one website per installation; each independent website uses a separate database; no tenant discriminator is used; JSONB only where genuinely schemaless data is needed |
| Eloquent | Persistence only; models live in infrastructure, mapped to/from domain objects |
| Laravel Migrations | Exclusive schema-change path (rule 17) |
| Redis | Cache, queue broker, scheduler/lock support |
| Laravel Queue | Async processing incl. outbox relay and event consumers |
| Laravel Scheduler | Time-based jobs (billing runs, report generation, outbox retries) |
| Docker | Dev and deployment packaging |
| GitHub Actions | CI/CD; production deploy requires human approval (rule 15) |

## 5. Frontend topology

- **Admin (`frontend/`)**: React + TypeScript SPA (Vite build, TanStack Query for server state) consuming backend JSON APIs. React Admin is not used (ADR 0006).
- **Public web (`public-web/`)**: Next.js SSR/SSG site consuming published/read-model APIs — the **public rendering layer** for CMS/Website Builder output.
- Both talk to the backend only through versioned HTTP APIs — never directly to the database.
- **Authentication:** Laravel Sanctum issues tokens for the Admin/API surface (ADR 0003); the AI agent authenticates through the same mechanism.

## 6. CMS & Website Builder

CMS and Website Builder are core capabilities (ADR 0007). **Content is not the same thing as Page Builder**: Content owns editorial objects and their lifecycle; Website Builder owns page composition and presentation structure.

The canonical page representation is **structured data (JSON)** — pages, sections/blocks/components, reusable components, page configuration, theme/template configuration, SEO metadata. **Arbitrary generated HTML is never the source of truth.**

```
Admin Builder → Page/Component Model → structured page representation
              → API / published read model → Next.js Renderer (public web)
```

- The **backend is the source of truth** for all builder data.
- **Published read models** serve the public site; **preview** renders authoritative draft state.
- The model supports responsive presentation, themes, SEO metadata, media/asset integration, and **preview vs published state** from the start.
- Evolution path (documented, not scheduled): V1 block-based editor → V2 drag & drop + responsive controls → V3 developer mode / custom components / SDK / marketplace.

## 7. Cross-cutting concerns

- **Installation boundary:** one installation equals one website and one database. Separate websites require separate installations and databases; there is no in-installation multi-tenancy. See `security.md`.
- **Audit:** domain-significant actions emit events; AI actions additionally write to the AI audit trail.
- **Observability:** structured logs, correlation/trace ids propagated into outbox rows and queue jobs.

## 8. Installation and ownership invariants

- `/setup` initializes one installation once. The first successfully created account becomes the installation's unique Owner.
- Exactly one Owner exists per installation. Owner identity is stored as a singleton installation invariant, not inferred from a role label or tenant membership.
- Super Admin receives delegated authority but does not replace or remove the Owner's accountability. Owner-only operations remain non-delegable.
- User, role, permission, content, URL, settings, event, queue, and reporting records belong directly to this installation. User-owned resources reference their owning `user_id` where applicable.
- Site media and personal media remain separate libraries. Site media is installation-wide; personal media belongs to its user. Transfer, approval, notification, and audit lineage must remain intact.
- Historical tenant-era migrations may mention legacy tenant columns while migrating old installations. Such historical references are not runtime tenancy and must not be reintroduced into current schemas or queries.

## 9. What this architecture deliberately excludes (V1)

- Microservices / separate deployables per context.
- Cross-context table access or joins.
- AI direct database access or arbitrary SQL (see `security.md`).
- Production database changes outside application migrations.
- Arbitrary HTML as the canonical page representation (see §6).
- Pre-built admin generators (React Admin) as the product foundation (ADR 0006).


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
