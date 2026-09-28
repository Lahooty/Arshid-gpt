# Domain Model

This document defines the bounded contexts and modeling conventions. Detailed aggregates per context are specified when each vertical slice is implemented; this file governs conventions and ownership.

## 1. Bounded contexts and ownership

Each context exclusively owns its tables, invariants, and public contracts.

| # | Context | Owns (domain responsibility) |
|---|---|---|
| 1 | Identity | Users, credentials, memberships, roles/permissions, tenant membership, sessions |
| 2 | Content | Content objects, versions, publication lifecycle |
| 3 | Experience | Experiential offerings, configurations, availability linkage |
| 4 | Commerce | Carts, orders, pricing application, checkout orchestration |
| 5 | CRM | Parties, relationships, leads, segments |
| 6 | Inventory | Stock levels, reservations, availability |
| 7 | Logistics | Shipments, fulfillment, delivery status |
| 8 | Business Rules | Rule definitions and evaluations invoked by other contexts via contracts |
| 9 | Workflow | Workflow definitions, executions, state transitions |
| 10 | Automation | Triggers, flows, cross-context automated actions (via contracts/events) |
| 11 | Payment | Payment intents, provider integrations, reconciliation |
| 12 | Document | Document templates, generated documents, render jobs |
| 13 | Notification | Notification templates, channel dispatch, preferences |
| 14 | Messaging | Conversations, messages, channel connectors |
| 15 | Asset | Media assets, derivatives, storage metadata |
| 16 | Search | Indexes and queries over published read models |
| 17 | Analytics | Tracking events, metrics, reporting read models |
| 18 | AI | Agent runtime, tool registry, permissions, prompts, AI audit trail |
| 19 | Scheduling | Calendars, availability, appointments, bookings |
| 20 | Integration | Third-party connectors, inbound webhooks, outbound API clients |
| 23 | Website Builder | Page composition and presentation structure: pages, sections/blocks/components, reusable components, page configuration as structured JSON, themes/templates, SEO metadata, preview vs published state (ADR 0007) |

> **Content ≠ Website Builder.** Content owns editorial objects and their lifecycle; Website Builder owns page composition/presentation structure and treats structured page data (JSON) as the source of truth — arbitrary HTML is never the canonical representation. Public rendering is Next.js' job; the backend stays the source of truth (see `architecture.md` §6).

> **Long-term domain map.** This table (23 contexts) maps the full domain. Code for a context is created only when the current vertical slice requires it — no speculative modules or tables.
| 21 | Subscription | Tenant plans, entitlements, tenant billing |
| 22 | Platform | Cross-cutting platform settings and utilities not owned elsewhere |
| 23 | Website Builder | Page composition and presentation structure: pages, sections/blocks/components, reusable components, page configuration as structured JSON, themes/templates, SEO metadata, preview vs published state (ADR 0007) |

> **Content ≠ Website Builder.** Content owns editorial objects and their lifecycle; Website Builder owns page composition/presentation structure and treats structured page data (JSON) as the source of truth — arbitrary HTML is never the canonical representation. Public rendering is Next.js' job; the backend stays the source of truth (see `architecture.md` §6).

> **Long-term domain map.** This table (23 contexts) maps the full domain. Code for a context is created only when the current vertical slice requires it — no speculative modules or tables.

## 2. Modeling conventions

- **Aggregates are consistency boundaries.** One transaction modifies exactly one aggregate. Cross-aggregate coordination is eventual, via events.
- **Repositories exist only for aggregate roots** (rule 6). Entities and value objects inside an aggregate are reachable only through the root.
- **Domain events are facts:** named in past tense (`OrderConfirmed`, `InventoryReserved`), carry the data consumers need, and are immutable.
- **Value objects** are used for concepts with equality-by-value (money, date ranges, addresses, ids).
- **Invariants live in the aggregate/domain services**, enforced on every state change — not in controllers (rule 10) and not in repositories (rule 11).

## 3. Example aggregate map (to be refined per slice)

> The following are illustrative of modeling style, not yet implemented.

- **Commerce:** `Order` (root) — `OrderLine`, `OrderStatus`; invariants: an order cannot be modified after confirmation; totals derive from lines + applied pricing.
- **Identity:** `User` (root), `Membership` (root, tenant-scoped); invariant: a user holds at most one membership per tenant per membership type.
- **Inventory:** `StockItem` (root); invariant: reservations never drive available stock below zero.

## 4. OutboxMessage — explicit non-aggregate

`OutboxMessage` is **infrastructure/integration persistence** (rule 7):

- Written in the same transaction as the domain change it announces.
- Consumed by the outbox relay to publish onto the Event Bus.
- Carries no business invariants, belongs to no bounded context's domain model, and must never be used as a read model, a queue for business work, or a source of truth.

## 5. Cross-context references

Contexts refer to each other by identity only (foreign ids in events/contracts). They never load another context's aggregates. Example: Commerce references `CustomerId` from CRM; it does not read the CRM customer table.

## 6. Validation sequence (rule 19)

The first implemented slice (Identity + one adjacent context, per `roadmap.md`) must prove: aggregate design, repository mapping, contract publication, outbox publication, event consumption, and tenant isolation — end to end — before the pattern is replicated to remaining contexts.
