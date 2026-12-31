# MASTER_CONTEXT.md — Arshida Project Truth

This document is the single source of truth for what Arshida is and how it is built. It was restored after a workspace crash (2026-09). If any other document disagrees with this one, this document wins until a human updates it via an ADR.

## 1. What Arshida is

Arshida is an **AI-Native Business Operating System** for one website/business instance: it runs core operations — content, commerce, CRM, inventory, logistics, payments, documents, messaging, scheduling, automation, and analytics — with AI acting as a permission-controlled Copilot/Agent alongside human users. Arshida V1 does **not** provide a multi-site CMS, site registry, or a control panel for managing multiple websites. Each deployment/account represents one Arshida site. A site's type and enabled business capabilities configure that one site; they do not create additional sites.

CMS and **Website Builder** are core product capabilities, not optional add-ons: page composition as structured data (never arbitrary HTML as the source of truth), rendered publicly through Next.js. See ADR 0007.

"AI-native" means AI is not a bolt-on chatbot. AI capabilities are designed into the architecture: the AI agent observes and acts through the same application contracts and events as every other actor, under explicit permissions.

## 2. Architectural style

| Decision | Value |
|---|---|
| Domain approach | Domain-Driven Design (DDD) |
| Integration style | Event-Driven Architecture |
| Deployment topology (V1) | **Modular Monolith** — explicitly not microservices |
| AI role | Permission-controlled Copilot/Agent |

Rationale in brief: a modular monolith gives us strong module boundaries (DDD bounded contexts) without the operational cost of distributed systems while the domain model is still being discovered. Event-driven integration keeps modules decoupled so the monolith can later be split if ever justified — but nothing in V1 is built assuming that split.

## 3. Technology stack

| Layer | Technology |
|---|---|
| Backend | **Laravel 13** (current stable; PHP 8.3–8.5) |
| Database | PostgreSQL |
| ORM / persistence | Eloquent — as persistence infrastructure only |
| Schema changes | Laravel Migrations exclusively |
| Cache / queues broker | Redis |
| Async work | Laravel Queue |
| Time-based work | Laravel Scheduler |
| In-process events | Laravel Events |
| Cross-module event propagation | Custom Event Bus abstraction |
| Reliability pattern | Transactional Outbox |
| Admin UI | React + TypeScript + Vite + TanStack Query (no React Admin) |
| Authentication | Laravel Sanctum |
| Public web | Next.js (public rendering layer for CMS/Website Builder) |
| Packaging | Docker |
| CI/CD | GitHub Actions |

Laravel version policy: use the current stable major release at implementation time; never hardcode an outdated version. Constraint form: `^13.0`.

## 4. Bounded contexts

The platform is partitioned into exactly **22 bounded contexts**. Each owns its domain data, invariants, and public contracts. This is the canonical inventory; other documents must refer to this list rather than maintain competing numbered inventories.

1. **Identity** — users, credentials, roles, permissions, authentication, and user lifecycle within the one installation.
2. **Content** — editorial pages/posts, categories, versions, and publication lifecycle.
3. **Website Builder** — page composition, structured page data, sections/blocks/components, reusable components, themes/templates, and preview/published presentation state. It is independent from Content (ADR 0007).
4. **Experience** — customer-facing experiential offerings and their configuration.
5. **Commerce** — carts, orders, pricing application, and checkout orchestration.
6. **CRM** — parties, relationships, leads, customer records, and segments.
7. **Inventory** — stock, reservations, and availability.
8. **Logistics** — shipments, fulfillment, and delivery orchestration.
9. **Business Rules** — declarative business-rule definitions and evaluation.
10. **Workflow** — workflow definitions, executions, and state machines.
11. **Automation** — triggers, flows, and automated actions across contexts through contracts/events.
12. **Payment** — payment intents, providers, transactions, and reconciliation.
13. **Document** — document templates, generation, storage metadata, and rendering.
14. **Notification** — notification templates, preferences, and dispatch across channels.
15. **Messaging** — conversations, messages, and communication channels.
16. **Asset** — media/assets, derivatives, versions, and storage metadata.
17. **Search** — indexing and querying across published/read-model data.
18. **Analytics** — events, metrics, and reporting read models.
19. **AI Operations** — permission-controlled agent runtime, Copilot/tool execution, prompts, and AI audit trail.
20. **Scheduling** — calendars, availability, appointments, and bookings.
21. **Integration** — third-party connectors, webhooks, and external API clients.
22. **Subscription** — plans, entitlements, and account subscription billing.

**Platform Infrastructure is not a bounded context.** It provides cross-cutting technical capabilities such as logging, cache, queue/runtime support, Event Bus plumbing, Outbox relay, monitoring, and tracing. It does not own domain data or business rules.

**Supporting modules resolved by ADR 0012:** Settings, URL and Malware Scan are not bounded contexts. Their code roots are supporting implementation modules, not additions to the canonical 22-context inventory. URL/routing capability is owned by Website Builder. Malware Scan is a cross-cutting security capability under Platform Infrastructure; Asset consumes its public scan contract and does not own scanner implementation. This classification does not authorize unrelated runtime or schema moves.

## 5. Non-negotiable rules

The canonical numbered list lives only in this section of `MASTER_CONTEXT.md`. `AGENTS.md` and `IMPLEMENTATION_PROTOCOL.md` enforce this inventory and must not maintain competing lists. See ADR 0011. Summary:

- Domain richness lives in the domain layer; controllers and repositories stay thin (rules 1, 2, 10, 11).
- Contexts are strictly encapsulated: no shared tables, no cross-context joins; integration via public contracts and domain events through the Event Bus (rules 3–6).
- `OutboxMessage` is infrastructure, not a domain aggregate (rule 7).
- Arshida V1 manages exactly one site per installation and one independent database per installation. Do not introduce site collections, tenant identifiers, memberships, cross-site administration, or multi-site provisioning. The installation database itself is the site-data boundary; no per-row tenant scoping or tenant-context resolution is required.
- AI is permission-controlled, with no unrestricted DB access and no arbitrary SQL (rules 12–14).
- Production changes require human approval and flow only through application migrations (rules 15–17).
- Critical tests are never deleted or weakened (rule 18).
- Architecture is validated with a vertical slice before scaling to all contexts; V1 stays a modular monolith (rules 19, 20).

## 6. Current state

- Repository foundation restored (this commit). Documentation complete.
- Architecture decisions recorded as ADRs: 0001 modular architecture (custom, no nwidart), 0002 single-installation website boundary (one installation, one website, one database; no tenant model), 0003 authentication (Sanctum), 0004 API naming (snake_case), 0005 test organization (module-local + root cross-cutting), 0006 admin frontend (React + TS + Vite + TanStack Query), 0007 CMS/Website Builder boundary, 0011 canonical 22 bounded contexts and Platform Infrastructure.
- **Context ownership baseline:** ADR 0012 and `docs/context-ownership-and-charters.md` define logical table ownership, Settings/URL resolution, 22 Context charters, and API/controller/job/command ownership. Architecture tests enforce the inventory and ownership register; this is not a claim that all 22 Contexts are implemented.
- **Current implementation baseline:** the repository contains site settings, site-type/capability profiles, and domain settings implemented with legacy tenant-scoped persistence. These are being refactored to installation-local singleton website configuration. See ADR 0008 and `docs/site-type-capabilities.md`.
- **Phase 2A profile scope — accepted by code/test evidence (2026-10-09).** The branch contains the site-type enum, capability-profile model, legacy tenant-scoped persistence, and the `SelectSiteType` application service. The persistence layer and tests must be converted to the single-installation model; existing tenant-isolation assertions are legacy and must be replaced with installation and permission-boundary tests. Domain tests reject duplicate capabilities, missing required baseline capabilities, and conflicting site-specific capabilities; optional reservation enablement is explicit and idempotent. CI passed for the implementation and test changes in [run 37960170387](https://github.com/Lahooty/Arshid-gpt/actions/runs/37960170387).
- **Boundary:** Phase 2A acceptance covers profile selection, validation, and persistence only. It does not establish that all 30 directed site-type transitions reconcile user role assignments, responsibilities, permission overrides, group compatibility, retries, and recovery; those remain Gate 2 acceptance requirements.
- Next implementation priority: close the remaining Gate 1 route-security gaps, then implement and prove all 30 Gate 2 migrations. Do not scaffold speculative business contexts.

## 7. How to evolve this document

Changes to scope, stack, bounded contexts, or the rules require an ADR in `docs/adr/` plus an update here. Silence or drift is not an option: if reality and this document diverge, fix the document or fix reality before continuing.


## 8. Owner and permission completeness (binding rules)

Every Arshida account/site has exactly one immutable Owner: the first user whose successful account-creation transaction creates the site. The identity is stored in `accounts.owner_user_id`; no role, level, group, wildcard flag, or client-provided value can create or transfer ownership. The actual Owner has full control across the site's permission system. Owner-class roles cannot confer owner-level or wildcard access to other members. See `AGENTS.md` and `IMPLEMENTATION_PROTOCOL.md`.

Every feature must include its permission registry entries, reversible migration, server-side enforcement, default/delegation rules, permission-matrix contract, and access-control tests in the same implementation slice. Permission definitions use the central `identity_permissions` registry and shared assignment tables unless a distinct domain-owned data model justifies otherwise. A feature without this permission work is not complete.


## 9. Access, ownership, and operational-control specification

The product-level rules for responsibility design, immutable ownership, fundamental-change approvals, user lifecycle, data ownership versus financial history, audit logging, rollback, and order/inventory/logistics handoffs are documented in `docs/access-responsibility-and-operations.md`.

That document is a product/architecture specification, not a claim that all behaviors are implemented. Implementation must follow `AGENTS.md` and `IMPLEMENTATION_PROTOCOL.md`, including the central permission registry, server-side enforcement, reversible migrations, single-installation boundaries, and tests.

The first code slice adds `OwnerAuthorizationPolicy` and account-aware permission reduction in `Modules\\Identity\\Domain\\Authorization`. This is a domain-level foundation only: application services must still source the owner ID from the trusted account record and use the account-aware authorization path for protected operations. The end-to-end owner lifecycle, persistence, workflows, notifications, and inventory/logistics behavior remain pending until implemented and tested.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
