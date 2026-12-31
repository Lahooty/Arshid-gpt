# ARSHIDA

**AI-Native Business Operating System**

Arshida is a business operating platform organized around Domain-Driven Design (DDD) and an Event-Driven Architecture, delivered as a **Modular Monolith** for V1.

> **Repository status (2026-10-09):** the Laravel 13 backend foundation and the current identity/authorization, site-profile, URL/SEO, and site-type migration slices are implemented and tested. Gates 1–3 are closed for the backend handlers and identity/profile data that currently exist, including automated coverage of all 30 directed site-type transitions. The product is **not yet release-ready**: real business capabilities across all six site types, the React admin UI, public-web delivery, and final operational/release acceptance remain outstanding. The migration gate does not claim to migrate business data for modules whose handlers do not yet exist. See [the roadmap](docs/roadmap.md), [phase status register](docs/phase-status-register.md), and [route-by-route authorization audit](docs/authorization-operation-context-audit.md).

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
7. Each installation serves exactly one website and one database; business records are installation-local and must not use tenant identifiers or membership-based site selection.
8. AI is permission-controlled; no unrestricted database access, no arbitrary SQL, no production deploys without human approval.

## Getting started

Review `MASTER_CONTEXT.md`, then `IMPLEMENTATION_PROTOCOL.md`, then `docs/roadmap.md` and the security documentation. Follow the implementation protocol before changing application code.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
