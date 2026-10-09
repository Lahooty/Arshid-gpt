# ARSHIDA

**AI-Native Business Operating System**

Arshida is a business operating platform organized around Domain-Driven Design (DDD) and an Event-Driven Architecture, delivered as a **Modular Monolith** for V1.

> **Repository status:** the Laravel 13 backend foundation and parts of the identity/authorization, site profile, URL/SEO, and migration-related work are implemented. The product is **not yet release-ready**: resource-by-resource security verification, complete site-type migration coverage, real business capabilities across all six site types, the React admin UI, and final acceptance remain in the delivery plan. See [the roadmap](docs/roadmap.md) for the agreed release-critical sequence and [the authorization operation-context audit](docs/authorization-operation-context-audit.md) for known security gaps.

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
├── backend/                   # Laravel 13 modular monolith
├── frontend/                  # React + TypeScript admin (implementation outstanding)
├── public-web/                # Next.js public web (implementation outstanding)
├── infrastructure/            # Docker, deployment, IaC
├── scripts/                   # Development tooling
├── tests/                     # Cross-cutting suites
└── .github/workflows/         # CI/CD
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

Review `MASTER_CONTEXT.md`, then `IMPLEMENTATION_PROTOCOL.md`, then `docs/roadmap.md` and the security documentation. Follow the implementation protocol before changing application code.
