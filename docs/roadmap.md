# Roadmap

Delivery plan for Arshida. Sequencing follows rules 19–20: validate the architecture with a vertical slice before scaling out; V1 is a modular monolith.

## Phase 0 — Foundation (current, done with this commit)

- [x] Repository structure restored
- [x] Engineering documentation (this docs set, AGENTS.md, MASTER_CONTEXT.md, IMPLEMENTATION_PROTOCOL.md)
- [x] Architecture decisions recorded as ADRs 0001–0007 (module strategy, tenancy, auth, API naming, tests, admin frontend, CMS/Website Builder boundary)
- [ ] Laravel 13 modular monolith skeleton (custom module layout per ADR 0001; enforced by architecture tests)
- [ ] Docker dev environment (backend + PostgreSQL + Redis + frontend)
- [ ] GitHub Actions CI (lint, static analysis, unit + feature tests)
- [ ] Module boundary enforcement tooling (architecture tests, e.g. dependency rules between contexts)

## Phase 1 — Architectural validation slice (Identity + one adjacent context)

Goal: prove every pattern end-to-end before replicating (rule 19).

- [ ] Identity context: users, memberships, roles/permissions, Sanctum token auth (ADR 0003)
- [ ] Event Bus abstraction + Transactional Outbox (relay via Queue)
- [ ] Contract test harness for one public application contract
- [ ] Tenant isolation enforced and tested end-to-end (ADR 0002 strategy)
- [ ] CI green including architecture/boundary tests

## Phase 2 — Core operating loop

Priorities informed by business needs; default order:

1. CRM (parties, relationships)
2. Commerce + Payment (orders, checkout, payment intents)
3. Inventory + Logistics (stock, reservations, shipments)
4. Notification + Messaging (templates, dispatch, conversations)

## Phase 3 — Content, Website Builder, Experience, Scheduling, Asset, Document, Search

Content lifecycle, **CMS + Website Builder V1 (block-based editor: structured page model, preview/published, themes, SEO metadata, published read models)** per ADR 0007, experiential offerings, calendars/bookings, media assets, document generation, and search projections. V2 (drag & drop + responsive controls) and V3 (developer mode / SDK / marketplace) follow the same ADR's evolution path.

## Phase 4 — Intelligence and automation

- [ ] Analytics (tracking events, reporting read models)
- [ ] Business Rules + Workflow (declarative rules, state machines)
- [ ] Automation (trigger/flow engine acting via contracts/events)
- [ ] AI Copilot (tool registry, permission-gated actions, audit trail) per `security.md`

## Phase 5 — Platform scale-out

- [ ] Integration (connectors, webhooks)
- [ ] Subscription (tenant plans, entitlements, tenant billing)
- [ ] Public-web read models + Next.js site
- [ ] Production hardening, observability, backup/DR runbooks in `infrastructure/`

## Standing rules during delivery

- One vertical slice at a time; no context scaffolding en masse (rule 19).
- No speculative work: a bounded context, service, interface, event, or table is created only when the current slice requires it — presence in the long-term domain map is not a reason to build it.
- No microservice extraction during V1 (rule 20).
- Every new contract ships with contract tests; every tenant-owned operation ships with isolation tests.
- Deviations from documented decisions require an ADR first.
