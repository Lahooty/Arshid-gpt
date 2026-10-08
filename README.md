# ARSHIDA

**AI-Native Business Operating System**

Arshida is a multi-tenant business operating platform organized around Domain-Driven Design (DDD) and an Event-Driven Architecture, delivered as a **Modular Monolith** for V1.

> **Repository status: crash-recovery bootstrap.** This commit restores the engineering foundation and documentation only. No application code, schema, or endpoints exist yet. See `docs/roadmap.md` for what comes next.

## Vision

Arshida is an operating system for running a business: identity, content, commerce, CRM, inventory, logistics, payments, documents, messaging, automation, analytics, and AI assistance — integrated through explicit domain contracts and events rather than hidden coupling.

AI is a first-class but **permission-controlled** participant: a Copilot/Agent that acts through the same application contracts as human users, never as a superuser.

## Architecture at a glance

- **Style:** Domain-Driven Design, Event-Driven Architecture, Modular Monolith (V1)
- **Backend:** Laravel 13 (PHP 8.3+), PostgreSQL, Redis
- **Admin:** React + TypeScript + Vite + TanStack Query (no React Admin)
- **Public web:** Next.js
- **Infrastructure:** Docker, GitHub Actions
- **Integration between modules:** public application contracts + domain events via a custom Event Bus abstraction with a Transactional Outbox

See `docs/architecture.md` for the full picture and `MASTER_CONTEXT.md` for the established project context.

## Repository layout

```
ARSHIDA/
├── AGENTS.md                  # Rules for AI coding agents
├── MASTER_CONTEXT.md          # Single source of project truth
├── IMPLEMENTATION_PROTOCOL.md # How features are implemented
├── docs/
│   ├── architecture.md
│   ├── domain-model.md
│   ├── api-style.md
│   ├── security.md
│   ├── standards-and-specifications.md
│   ├── roadmap.md
│   └── adr/                   # Architecture Decision Records
├── backend/                   # Laravel 13 modular monolith foundation
├── frontend/                  # React + TypeScript admin (empty — not yet implemented)
├── public-web/                # Next.js public web (empty — not yet implemented)
├── infrastructure/            # Docker, deployment, IaC (nginx config)
├── scripts/                   # Development tooling (bootstrap.sh)
├── tests/                     # Cross-cutting suites (architecture, bootstrap tooling)
└── .github/workflows/         # CI/CD (CI workflow)
```

## Non-negotiable engineering rules

The short version. The full list with rationale lives in `IMPLEMENTATION_PROTOCOL.md` and `docs/security.md`.

1. Fat Domain, Thin Controller — business logic lives in the domain layer, never in controllers.
2. Eloquent is persistence infrastructure, not the domain model.
3. No direct cross-context database access and no cross-context table joins.
4. Bounded contexts communicate only through public application contracts and domain events.
5. Repositories work with Aggregate Roots only.
6. `OutboxMessage` is infrastructure/integration persistence, **not** a domain aggregate.
7. Tenant isolation is mandatory; tenant identity comes from authenticated membership, never from client input.
8. AI is permission-controlled; no unrestricted database access, no arbitrary SQL, no production deploys without human approval.

## Getting started

There is nothing to run yet. Read `MASTER_CONTEXT.md`, then `IMPLEMENTATION_PROTOCOL.md`, then the `docs/` directory, in that order.
