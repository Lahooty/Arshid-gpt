# Roadmap

Delivery plan for Arshida. Sequencing follows rules 19–20: validate the architecture with a vertical slice before scaling out; V1 is a modular monolith.

## Phase 0 — Foundation (current, done with this commit)

- [x] Repository structure restored
- [x] Engineering documentation (this docs set, AGENTS.md, MASTER_CONTEXT.md, IMPLEMENTATION_PROTOCOL.md)
- [ ] Laravel 13 modular monolith skeleton (module layout per `architecture.md`)
- [ ] Docker dev environment (backend + PostgreSQL + Redis + frontend)
- [ ] GitHub Actions CI (lint, static analysis, unit + feature tests)
- [ ] Module boundary enforcement tooling (architecture tests, e.g. dependency rules between contexts)

## Phase 1 — Architectural validation slice (Identity + one adjacent context)

Goal: prove every pattern end-to-end before replicating (rule 19).

- [ ] Identity context: users, memberships, roles/permissions, token auth
- [ ] Event Bus abstraction + Transactional Outbox (relay via Queue)
- [ ] Contract test harness for one public application contract
- [ ] Tenant isolation enforced and tested end-to-end
- [ ] First ADRs recorded (module layout, event bus, outbox, tenancy approach)
- [ ] CI green including architecture/boundary tests

## Phase 2 — Core operating loop

Priorities informed by business needs; default order:

1. CRM (parties, relationships)
2. Commerce + Payment (orders, checkout, payment intents)
3. Inventory + Logistics (stock, reservations, shipments)
4. Notification + Messaging (templates, dispatch, conversations)

## Phase 3 — Content, Experience, Scheduling, Asset, Document, Search

Content lifecycle, experiential offerings, calendars/bookings, media assets, document generation, and search projections.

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
- No microservice extraction during V1 (rule 20).
- Every new contract ships with contract tests; every tenant-owned operation ships with isolation tests.
- Deviations from documented decisions require an ADR first.
