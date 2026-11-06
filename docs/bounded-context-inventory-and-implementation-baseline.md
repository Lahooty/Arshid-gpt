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

## Supporting modules ownership resolution — completed

The code/data ownership audit is recorded in ADR 0012 and the authoritative register is `docs/context-ownership-and-charters.md`.

- `Settings` is not a Context and is not a permanent owner. Its current implementation concerns have been assigned to Experience, Scheduling, Identity, Inventory, CRM, Website Builder, Integration and Content according to their domain invariants.
- `Url` is not a Context. URL identity, canonical routing, slug/pattern policy, redirects, short links, tombstones and sitemap policy are assigned to Website Builder.
- Both `Modules/Settings` and `Modules/Url` remain transitional code locations. This classification does not authorize code moves, table renames, schema changes or data migration.
- The migration/table register identifies one logical owner per current table. Identity remains the owner of the permission registry even when feature migrations register permission keys.
- Platform Infrastructure owns cache, queue, session and Outbox transport plumbing only; it does not own business configuration.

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

## Phase 1 ownership audit results

The previously listed ownership audits are now completed as documentation and architecture-classification outputs:

1. Settings ownership is assigned by domain responsibility; no catch-all Settings Context is created.
2. URL/routing ownership is assigned to Website Builder; no twenty-third Context is created.
3. API/controller ownership is mapped for the 96 routes in the audited `backend/routes/api.php`; jobs and the Event Bus relay command are mapped in the ownership register.
4. All 22 Context charters record purpose, data, invariants, operations, events, dependencies, authorization boundary, implementation evidence and exclusions. Unimplemented capabilities are explicitly marked as not implemented.
5. Architecture tests verify the canonical 22, charter coverage, unique table ownership, migration table registration, API controller inventory, job/command ownership, and absence of direct imports of another Context's persistence internals. Existing domain-layer and HTTP-controller boundary tests remain in place.

The audit assigns logical ownership; it does not claim that all 22 Contexts have been implemented. Moving transitional code, renaming tables, changing schemas or implementing missing vertical slices is outside Phase 1 and requires separate approval.

## Acceptance rule

This baseline is accepted as an inventory only. A context may be marked implemented or complete only when its owned domain behavior, persistence, authorization, public contracts, failure handling, and automated tests are evidenced. Documentation, directory names, route names, permission keys, or a green CI run alone are insufficient.
