# Bounded Context Inventory and Implementation Baseline

- **Checked:** 2026-11-06
- **Branch:** `backend`
- **Baseline commit:** `aec6b1eecc397c1d8adbf4f63cf36e5eab6fc80f`
- **Decision:** ADR 0011 — exactly 22 bounded contexts
- **Purpose:** Evidence-backed repository baseline for Phase 1 architecture validation. This is an inventory, not a completion claim.

## Audit method and limits

The baseline was produced from the complete recursive Git tree at the baseline commit, the `backend/app/Modules` directory structure, registered API routes, the application service provider, database migrations, integration-event/consumer implementations, and the existing test tree.

A dedicated module directory is strong evidence of an explicit module boundary, but its absence is not proof that no related code exists elsewhere. Conversely, a controller, permission key, migration, or infrastructure service alone does not prove that a bounded context has been implemented. Statuses below distinguish an identifiable implementation foundation from a complete domain capability.

## Canonical 22-context inventory

| # | Bounded Context | Repository evidence at baseline | Baseline status |
|---:|---|---|---|
| 1 | Identity | Dedicated `backend/app/Modules/Identity` domain/application/infrastructure code; account, person, authorization, responsibility and user-management persistence; extensive feature/unit tests. | **Implemented foundation; partial scope.** Not a claim that every Identity capability or UI is complete. |
| 2 | Content | Dedicated `backend/app/Modules/Content`; content page repository/application/domain; API CRUD; published/unpublished/deleted integration events; lifecycle and ordering tests. | **Implemented vertical slice; partial scope.** Full CMS/editorial operations and public rendering are not established by this evidence. |
| 3 | Website Builder | No dedicated `backend/app/Modules/WebsiteBuilder` root or equivalent builder domain module appears in the recursive tree. ADR 0007 and architecture documents define the boundary only. | **Not implemented as a bounded-context module.** Architecture defined; executable builder capability not evidenced. |
| 4 | Experience | No dedicated module root or evidence of a complete executable experience-offering domain slice in the audited module tree. | **Not evidenced / planned.** |
| 5 | Commerce | No dedicated module root or complete cart/order/pricing/checkout slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 6 | CRM | No dedicated module root or complete party/lead/relationship slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 7 | Inventory | No dedicated module root or stock/reservation slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 8 | Logistics | No dedicated module root or shipment/fulfillment slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 9 | Business Rules | No dedicated module root or executable rule-definition/evaluation slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 10 | Workflow | No dedicated module root or workflow-definition/execution slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 11 | Automation | No dedicated module root or trigger/flow/action orchestration slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 12 | Payment | No dedicated module root or payment-intent/transaction/reconciliation slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 13 | Document | No dedicated module root or document-template/generation slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 14 | Notification | Delivery-policy tables and shared delivery infrastructure exist, but no dedicated notification domain module, template lifecycle, or channel dispatcher is evidenced in the audited tree. | **Infrastructure foundation only; domain context not evidenced.** |
| 15 | Messaging | No dedicated module root or conversation/message domain slice evidenced in the audited tree. | **Not evidenced / planned.** |
| 16 | Asset | Dedicated `backend/app/Modules/Asset`; separate Site/User asset models, versions, derivatives, usage, transfer, cleanup and watermark domain/service code; extensive feature/unit tests. | **Implemented backend foundation; partial scope.** Frontend gallery and operational storage migration remain outside this backend inventory. |
| 17 | Search | No dedicated module root or indexing/query projection implementation evidenced in the audited tree. | **Not evidenced / planned.** |
| 18 | Analytics | No dedicated module root or metrics/reporting read-model implementation evidenced in the audited tree. | **Not evidenced / planned.** |
| 19 | AI Operations | No dedicated module root or permission-controlled agent/tool runtime evidenced in the audited tree. | **Not evidenced / planned.** |
| 20 | Scheduling | Calendar/time-related settings primitives exist under Settings, but no dedicated Scheduling module or appointment/booking lifecycle is evidenced. | **Supporting primitives only; bounded-context implementation not evidenced.** |
| 21 | Integration | Shared Event Bus/Outbox, delivery policies, consumer receipts, one Content-to-URL consumer, and integration administration endpoints exist. No dedicated `Modules/Integration` domain module or broad connector/webhook/API-client lifecycle is evidenced. | **Cross-context integration foundation exists; domain context partial/not established.** |
| 22 | Subscription | No dedicated module root or plans/entitlements/subscription-billing slice evidenced in the audited tree. | **Not evidenced / planned.** |

## Supporting modules requiring ownership decisions

These are actual module roots but are deliberately not counted among the 22 contexts until their domain ownership is audited.

### Settings

A substantial `backend/app/Modules/Settings` module exists. Its current code includes business profile, tenant localization/settings, measurement units, site type/capabilities, site identity, country/region, domain, SEO, sitemap, and tenant URL settings.

This module appears to combine several concerns. It must not automatically become a bounded context or be moved wholesale into Platform Infrastructure. The next ownership audit must inspect, for each concern:
- persisted tables and aggregate/invariant ownership;
- application services and API/controller entry points;
- consumers and dependencies;
- whether the behavior is domain policy, account/site configuration, or technical runtime configuration;
- the appropriate owner among the 22 contexts.

### URL

A separate `backend/app/Modules/Url` module exists. It contains URL identity, slug/pattern, redirect, short-link, sitemap services/controllers, persistence, and the Content lifecycle consumer.

The audit must decide whether URL identity/redirect/short-link behavior is a distinct domain capability, belongs to Content/Website Builder or another owner, or should be split by responsibility. The existence of a module alone does not settle the bounded-context question.

## Cross-cutting infrastructure

The repository contains `backend/app/Infrastructure/EventBus`, including Event Bus/Outbox infrastructure. The audited implementation includes:
- `outbox_messages`, replication and notification delivery-policy tables;
- integration consumer receipts and aggregate offsets;
- versioned Content lifecycle integration events;
- `SyncPublishedContentUrlIdentity` as a real consumer;
- consumer idempotency and aggregate-order handling in the consumer implementation.

This is classified as **Platform Infrastructure / cross-context plumbing**, not a 23rd bounded context. Integration domain ownership remains a separate question under context 21.

## Module-boundary snapshot

At the baseline commit, the dedicated module roots under `backend/app/Modules` are exactly:

- Asset
- Content
- Identity
- Settings
- Url

Therefore, only three canonical contexts have direct dedicated module-root matches: Identity, Content, and Asset. Integration has infrastructure and consumer evidence outside a dedicated context root. Website Builder and the remaining contexts do not have dedicated module roots in this snapshot.

This is a structural count only. It is **not** a project-completion percentage and must not be presented as “3 of 22 complete.”

## Findings and required next audits

1. **Settings ownership audit:** map every Settings aggregate/table/service/controller to one of the 22 contexts or Platform Infrastructure; identify mixed ownership and proposed boundaries. No code movement in this audit.
2. **URL ownership audit:** trace URL identity, redirect, short-link, sitemap, and Content consumer contracts; decide ownership and split boundaries with explicit evidence.
3. **Application/API ownership map:** map all registered controllers/routes, jobs, console commands, migrations, and persistence tables to their owning context. Identify unowned or cross-context access.
4. **Context charters:** for all 22 contexts record purpose, owned data, invariants, commands/queries, events published/consumed, dependencies, authorization boundary, current implementation evidence, tests, and explicit exclusions.
5. **Architecture enforcement:** define tests for forbidden direct cross-context persistence access and allowed versioned contracts. Do not introduce new module scaffolding until the ownership map and charters are approved.

## Acceptance rule

This baseline is accepted as an inventory only. A context may be marked implemented or complete only when its owned domain behavior, persistence, authorization, public contracts, failure handling, and automated tests are evidenced. Documentation, directory names, route names, permission keys, or a green CI run alone are insufficient.
