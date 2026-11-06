# Architecture

Arshida is an AI-native business operating system built with Domain-Driven Design, an Event-Driven Architecture, and a Modular Monolith topology for V1. Each independent site runs with its own database and user/SID namespace; any retained `tenant_id` scopes data only inside that site's database.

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
- **Transactional Outbox:** inside the same DB transaction as the state change, the application inserts rows into `outbox_messages` (payload, event type, occurred-at, tenant, trace). A relay process (Laravel Queue worker) reads pending rows and publishes to the Event Bus, marking them sent. Delivery is at-least-once; consumers must be idempotent.

`OutboxMessage` is infrastructure/integration persistence (rule 7): no business invariants, no aggregate root, no domain behavior.

## 4. Backend stack roles

| Component | Role |
|---|---|
| Laravel 13 (PHP 8.3–8.5) | HTTP, console, queue, scheduler, DI container |
| PostgreSQL | System of record for one deployed site; independent sites use separate databases; retained `tenant_id` scopes data inside that site's database; JSONB only where genuinely schemaless data is needed |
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

- **Tenancy:** enforced at the application/repository layer; see `security.md`.
- **Audit:** domain-significant actions emit events; AI actions additionally write to the AI audit trail.
- **Observability:** structured logs, correlation/trace ids propagated into outbox rows and queue jobs.

## 8. What this architecture deliberately excludes (V1)

- Microservices / separate deployables per context.
- Cross-context table access or joins.
- AI direct database access or arbitrary SQL (see `security.md`).
- Production database changes outside application migrations.
- Arbitrary HTML as the canonical page representation (see §6).
- Pre-built admin generators (React Admin) as the product foundation (ADR 0006).
