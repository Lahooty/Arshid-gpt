# Domain Model

This document defines the bounded contexts and modeling conventions. Detailed aggregates per context are specified when each vertical slice is implemented; this file governs conventions and ownership.

## 1. Bounded contexts and ownership

Each context exclusively owns its tables, invariants, and public contracts. The canonical inventory contains exactly 22 contexts and is maintained in `MASTER_CONTEXT.md` §4 (ADR 0011). This document summarizes ownership; it does not define a competing context count.

| Context | Owns (domain responsibility) |
|---|---|
| Identity | Users, credentials, memberships, roles/permissions, account membership, authentication |
| Content | Editorial pages/posts, categories, versions, publication lifecycle |
| Website Builder | Page composition, structured page representation, sections/blocks/components, reusable components, themes/templates, preview/published state |
| Experience | Experiential offerings and configurations |
| Commerce | Carts, orders, pricing application, checkout orchestration |
| CRM | Parties, relationships, leads, customer records, segments |
| Inventory | Stock levels, reservations, availability |
| Logistics | Shipments, fulfillment, delivery status |
| Business Rules | Rule definitions and evaluations invoked through contracts |
| Workflow | Workflow definitions, executions, state transitions |
| Automation | Triggers, flows, cross-context automated actions via contracts/events |
| Payment | Payment intents, provider integrations, transactions, reconciliation |
| Document | Document templates, generated documents, rendering |
| Notification | Notification templates, preferences, channel dispatch |
| Messaging | Conversations, messages, communication channels |
| Asset | Media assets, derivatives, versions, storage metadata |
| Search | Indexes and queries over published read models |
| Analytics | Tracking events, metrics, reporting read models |
| AI Operations | Permission-gated agent runtime, tool execution, prompts, AI audit trail |
| Scheduling | Calendars, availability, appointments, bookings |
| Integration | Third-party connectors, inbound webhooks, outbound API clients |
| Subscription | Plans, entitlements, account subscription billing |

**Content ≠ Website Builder.** Content owns editorial objects and their lifecycle; Website Builder owns page composition and presentation structure. Structured page data is the source of truth; arbitrary HTML is not canonical. Public rendering is Next.js' job; the backend remains the source of truth (ADR 0007).

**Platform Infrastructure is not a bounded context.** It provides cross-cutting technical capabilities and does not own domain data or business rules (ADR 0011).

**Settings and URL are not bounded contexts.** Their current code roots are transitional implementation locations. Their domain data and operations are assigned to the existing 22 contexts in `docs/context-ownership-and-charters.md` §2–§3. In particular, URL/routing capability is owned by Website Builder; site configuration concerns are distributed by domain responsibility. No twenty-third Context or generic Settings owner is introduced.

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


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
