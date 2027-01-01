# Arshida — Context Ownership Audit and Charters

> **Schema inventory caveat (2026-12-11):** This document contains legacy table names and tenant-era ownership notes from the earlier implementation baseline. It is an ownership/history register, not a statement that these tables or runtime boundaries remain valid. ADR 0002 and `docs/architecture.md` define the target: one installation, one website, one database, direct user ownership, and no runtime tenant or membership layer. Reconcile this register as the remaining backend refactor is completed.

**Status:** Phase 1 ownership baseline — refreshed against branch `backend`; media transfer lineage ownership added on 2026-12-03. The refresh includes the Automation campaign queue metadata migration and its execution-preparation job.  
**Decision scope:** architecture classification and ownership documentation only. No runtime code, schema, data, or deployment changes are authorized by this document.

## 1. Binding decisions

1. Arshida has exactly the 22 bounded contexts listed in `MASTER_CONTEXT.md` §4 and ADR 0011. This inventory is accepted and is not reopened by this audit.
2. Every domain table, invariant, public contract, and application operation has exactly one owning bounded context. A consumer may hold a read model or an external identity, but it does not become owner of the source data.
3. Platform Infrastructure owns technical runtime persistence only. It is not a catch-all for business settings or business data.
4. `Settings` and `Url` are legacy/supporting code roots, not additional bounded contexts. Their current files are transitional implementation locations. The logical owners are assigned below. Moving code or tables is a later implementation change and requires its own migration plan and tests.
5. A table containing a foreign identifier from another context does not transfer ownership of the referenced aggregate. Cross-context references are identifiers only; no cross-context joins or direct repository/model access are permitted.
6. Existing implementation evidence is distinguished from target ownership. An assigned owner does not mean the corresponding Context is fully implemented.
7. Where a Context has no current tables, its charter defines its domain responsibility and boundary without inventing tables, APIs, events, or implemented behavior.

## 2. Current persistence ownership register

The following is the authoritative logical owner register for current business tables. Migration files remain centrally located under Laravel's migration directory; their location does not change the table owner. Permission catalog and assignment tables belong to Identity even when a feature migration registers a permission for another Context.

| Table | Logical owner | Current code location / note |
|---|---|---|
| `users`, `password_reset_tokens` | Identity | Laravel user model, authentication, credential recovery and retained deletion metadata |
| `accounts` | Identity | `Modules/Identity` |
| `identity_memberships`, `identity_membership_history` | Identity | Legacy membership identity and retained membership history |
| `identity_responsibility_assignment_history`, `identity_invitation_history` | Identity | Retained responsibility-assignment and invitation lifecycle history |
| `identity_permissions` | Identity | Central permission registry |
| `identity_roles` | Identity | `Modules/Identity` |
| `identity_role_permissions` | Identity | `Modules/Identity` |
| `identity_groups` | Identity | `Modules/Identity` |
| `identity_group_roles` | Identity | `Modules/Identity` |
| `identity_user_groups` | Identity | `Modules/Identity` |
| `identity_membership_roles` | Identity | Per-membership primary role assignment; overrides legacy group-derived roles |
| `identity_user_permission_overrides` | Identity | `Modules/Identity` |
| `identity_responsibilities` | Identity | Responsibility policy |
| `identity_responsibility_permissions` | Identity | Permission assignment |
| `identity_membership_responsibilities` | Identity | Responsibility assignment lifecycle |
| `identity_responsibility_audit_events` | Identity | Authorization audit |
| `identity_super_admins`, `identity_authority_audit_events` | Identity | Owner-controlled authority and authority audit |
| `identity_code_catalog` | Identity | Group/role code registry |
| `identity_operation_permission_keys`, `identity_catalog_followup_permission_keys`, `identity_builtin_template_permission_keys` | Identity | Permission-key and built-in template permission registries |
| `identity_invitations` | Identity | Member invitation lifecycle |
| `identity_activity_logs` | Identity | Member/account activity |
| `identity_otp_gateways`, `identity_otp_challenges` | Identity | OTP provider configuration, encrypted credentials and challenge lifecycle |
| `identity_settings` | Identity | Identity-specific settings only |
| `identity_site_owner`, `identity_user_roles`, `identity_user_responsibilities` | Identity | Direct installation Owner, direct user-role and direct responsibility assignments |
| `automation_campaigns`, `automation_campaign_runs`, `automation_campaign_audit_events` | Automation | Campaign definitions, trigger/audience/channel configuration, versioned message snapshots, idempotent scheduled-run records, queue/preparation timestamps and campaign audit |
| `identity_site_type_migrations` | Experience | Site-type capability migration/reconciliation state |
| `persons` | Identity | Identity person record |
| `person_login_identities` | Identity | Login identity binding |
| `person_identity_documents` | Identity | Identity verification documents |
| `person_identity_audits` | Identity | Identity audit trail |
| `user_localization_settings` | Identity | Per-user locale/time display preference |
| `content_pages`, `content_page_author_history`, `content_page_ownership_history`, `content_page_moderation_history` | Content | `Modules/Content`; editorial ownership, moderation and lifecycle history |
| `content_comments`, `content_comment_moderation_history` | Content | Page comments and immutable moderation history |
| `tenant_site_seo` | Content | Site-wide editorial/SEO defaults; page-level SEO remains Content data |
| `tenant_site_profiles` | Experience | Site-type and enabled experience profile |
| `tenant_site_countries` | Experience | Site's country selection |
| `tenant_site_identities` | Website Builder | Site-facing name, title, tagline, branding and presentation identity |
| `tenant_business_profiles` | CRM | Legal/business party profile; CRM owns the party record |
| `tenant_measurement_unit_profiles` | Inventory | Unit system and enabled measurement units |
| `tenant_settings` | Scheduling | Site timezone/calendar/week settings; shipping-location value is an external Logistics identifier, not an owned Logistics record |
| `locations` | Scheduling | Business/service locations and timezone; Logistics may reference location IDs but owns fulfillment/shipment data |
| `business_hours` | Scheduling | Weekly operating availability |
| `holidays` | Scheduling | Date-based closure/holiday rules |
| `tenant_url_settings` | Website Builder | Canonical URL patterns and slug policies |
| `url_identities` | Website Builder | Canonical path identity for published resources |
| `url_redirects` | Website Builder | Redirect history and resolution |
| `short_links` | Website Builder | Short-link codes and targets |
| `url_content_tombstones` | Website Builder | Deleted-content URL lifecycle marker |
| `tenant_site_sitemaps` | Website Builder | Sitemap inclusion/output policy |
| `tenant_site_domains` | Integration | Domain verification and external DNS/HTTPS integration state |
| `integration_consumer_receipts` | Integration | Idempotent event-consumer receipts |
| `integration_aggregate_sequences`, `integration_consumer_aggregate_offsets` | Integration | Per-aggregate event ordering and consumer offsets |
| `replication_policies` | Integration | Internal replication delivery policy |
| `outbox_deliveries` | Integration | Event delivery attempts and status |
| `notifications`, `notification_delivery_policies` | Notification | Database notification records and delivery policy |
| `outbox_messages` | Platform Infrastructure | Transactional outbox transport record; not a domain aggregate |
| `media_malware_scan_records` | Platform Infrastructure | Malware Scan technical audit of pending, clean, infected and failed file scans; stores content hashes and scanner outcomes, not media ownership |
| `cache`, `cache_locks`, `sessions` | Platform Infrastructure | Laravel cache and session runtime |
| `jobs`, `job_batches`, `failed_jobs` | Platform Infrastructure | Queue runtime |
| `site_media_folders`, `site_media_assets`, `site_media_asset_versions` | Asset | Site media library |
| `site_media_derivatives`, `site_media_usages` | Asset | Site media derivatives and usage |
| `site_media_watermark_presets`, `site_media_audit_events` | Asset | Site watermark and audit |
| `user_media_folders`, `user_media_assets`, `user_media_asset_versions` | Asset | User media library |
| `user_media_derivatives`, `user_media_watermark_presets` | Asset | User media derivatives and watermark |
| `user_media_audit_events` | Asset | User media audit |
| `site_media_library_settings`, `user_media_library_settings`, `media_upload_idempotencies` | Asset | Independent Site/User media settings and upload idempotency |
| `site_media_processing_settings`, `site_media_processing_setting_events` | Asset | Installation-wide Site Media and owner-scoped Personal Media processing policies and revisioned settings audit |
| `user_media_processing_settings`, `user_media_processing_setting_events` | Asset | Independent Personal Media upload/conversion/processing policies and revisioned settings audit |
| `media_asset_transfer_lineages` | Asset | Durable cross-library transfer lineage, original-owner attribution, and destination deduplication |
| `media_asset_purge_operations` | Asset | Durable purge manifest, retry state and recovery lifecycle |
| `media_asset_transfer_operation_leases` | Asset | Active transfer heartbeat and reconciliation lease |
| `media_library_settings` | Asset | Single legacy table created by the media policy migration and retired by the Site/User settings split migration; historical only |

**Migration note:** The migration files at the refreshed backend baseline were inspected, including schema create/alter/drop operations and the dynamic `createSettingsTable` helper that creates the two active library-settings tables. The OTP challenge identity-binding and email-delivery configuration migrations are included; `identity_otp_gateways` and `identity_otp_challenges` remain Identity-owned. Email delivery configuration extends the Identity-owned gateway record and does not create a separate persistence owner. `identity_permissions` is owned by Identity even where Content, Asset, or Integration migrations insert permission catalog rows. Such migrations are allowed to register keys through the approved Identity registry; they do not own or redefine Identity authorization tables. Framework cache/queue tables are Platform Infrastructure. The retired `media_library_settings` table is migration history only; the active settings tables are the separate Site/User tables listed above.

## 3. Settings and URL resolution

### Settings

`Settings` is not a bounded context and is not a permanent owner. Existing classes under `Modules/Settings` are transitional code locations. Logical ownership is resolved as follows:

| Existing concern | Owner | Boundary |
|---|---|---|
| Site type and experience capability profile | Experience | Which business/site experience is enabled; subscription entitlements remain Subscription-owned |
| Site country selection | Experience | Site configuration; reference geography is not a new Context |
| Business/service locations, hours, holidays, timezone/calendar | Scheduling | Availability and operating-time rules |
| User locale and calendar preference | Identity | User preference, not site scheduling policy |
| Measurement units | Inventory | Canonical stock/product quantity units; Commerce consumes through contracts |
| Business/legal profile | CRM | Organization/party identity; customer relationships remain CRM |
| Site name, tagline, logo, favicon and presentation identity | Website Builder | Site presentation metadata |
| Site domain, verification and HTTPS configuration | Integration | External domain/DNS verification boundary |
| Site SEO defaults | Content | Editorial defaults; individual content metadata belongs to its content aggregate |
| Sitemap policy and canonical URL patterns | Website Builder | URL identity, canonical paths, redirects and sitemap output |
| Generic technical runtime configuration | Platform Infrastructure | Only non-domain technical configuration; never business data |

The mixed `tenant_settings` row is assigned to Scheduling because its principal invariant is timezone/calendar interpretation. Its `default_shipping_location_id` is a reference only; Logistics must validate/use that identity through a contract and must not gain write access to the Scheduling table.

### URL

There is no twenty-third URL Context. The canonical URL/routing capability is assigned to **Website Builder**, because it owns the site's presentation/routing contract across published resource types. Website Builder owns URL identities, canonical paths, slug/pattern policy, redirects, short links, tombstones and sitemap policy/output. Content and future resource Contexts provide resource identity and lifecycle facts; they do not write URL tables directly. The existing Content → URL event consumer is retained as the current integration adapter and must be migrated to the Website Builder public contract when that Context's vertical slice is implemented.

The existing `Modules/Url` root is therefore a transitional code location for Website Builder-owned capability, not a new Context. This is a logical ownership decision only; no code move, table rename or schema migration is part of Phase 1.

### Malware Scan

Modules/MalwareScan is a supporting security module, not a twenty-third bounded context. It owns the scanner contract, ClamAV adapter and technical scan-attempt audit. The media_malware_scan_records table is Platform Infrastructure-owned technical persistence; it records the file hash, library context, verdict and scanner failure without taking ownership of Site or Personal Media assets.

Asset calls Malware Scan through its public application contract. Both Site Media and Personal Media use the same scanner implementation, while their asset ownership, storage, permissions, quotas and publication lifecycles remain separate. A scan must return a hash-matched clean verdict before media processing can begin. Infected, unavailable, timed-out or indeterminate scans fail closed.


## 4. The 22 Context charters

Each charter records purpose, owned data, invariants, commands/queries, events, dependencies, authorization boundary, implementation evidence, test evidence and exclusions. “Not implemented” is an explicit status, not a gap filled with invented design.

### 1. Identity
- **Purpose:** authenticate a person and govern account membership, identity lifecycle and authorization.
- **Owns:** users, accounts, memberships, credentials, roles, groups, permission catalog/assignments, invitations, responsibility assignments, identity documents and identity audit.
- **Invariants:** one account membership per identity under the current product rule; immutable account Owner; client input never establishes tenant or authority; pending assignments never authorize.
- **Commands / Queries:** authenticate/logout; resolve current account; manage member profile, group, role, responsibility, invitation and permission.
- **Events:** identity/member lifecycle events are to be versioned before publication; no unverified event names are declared here.
- **Dependencies:** other Contexts consume Identity authorization contracts; Identity does not read their domain tables.
- **Authorization:** Sanctum actor + server-derived account + Identity policy/permission registry.
- **Evidence:** implemented foundation in `Modules/Identity`; route and security review is tracked separately in `docs/api-route-status.md`.
- **Tests:** Identity feature/unit tests exist; complete security acceptance remains separately tracked.
- **Excludes:** business/customer records, content, media and subscription entitlements.

### 2. Content
- **Purpose:** manage editorial information and its publication lifecycle.
- **Owns:** pages/posts, categories, editorial versions, publication state and editorial SEO metadata.
- **Invariants:** tenant-scoped identity; valid structured content; publication transitions are explicit; consumers receive immutable facts.
- **Commands / Queries:** create/read/update/delete pages and publish/unpublish.
- **Events:** implemented page published, unpublished and deleted contracts; URL consumer handles URL lifecycle.
- **Dependencies:** Identity for authorization; Asset by identity/usage contract; URL via events; Website Builder only through explicit structured-content contracts.
- **Authorization:** Content permissions enforced server-side; tenant derived from authenticated account.
- **Evidence:** real page CRUD and Content → URL event slice with tests.
- **Tests:** Page CRUD, lifecycle, tenant isolation and Content-to-URL consumer tests exist; this is not full CMS acceptance.
- **Excludes:** page layout composition, themes, arbitrary HTML as source of truth, URL redirect persistence.

### 3. Website Builder
- **Purpose:** compose and present site pages using structured blocks and reusable design assets.
- **Owns:** page composition, sections/blocks/components, reusable components, themes/templates, builder preview and presentation state.
- **Invariants:** structured schema is canonical; renderer output is not the source of truth; Content editorial lifecycle remains separately owned.
- **Commands / Queries:** builder document read/write, component/template management, preview and publish handoff; exact API contract is future slice work.
- **Events:** none currently evidenced.
- **Dependencies:** Content for editorial references; Asset for media references; URL for canonical routing.
- **Authorization:** builder-specific permissions under Identity.
- **Evidence:** architecture boundary documented by ADR 0007; independent executable module is not yet evidenced.
- **Tests:** No builder-specific executable acceptance suite is evidenced.
- **Excludes:** editorial page lifecycle, media binary storage, URL redirect ownership.

### 4. Experience
- **Purpose:** configure the customer-facing site/business experience and its capability profile.
- **Owns:** site-type selection, enabled experience profile and experience-specific configuration.
- **Invariants:** one site profile per account; capability combinations validated; site-type changes use explicit migration/reconciliation workflow.
- **Commands / Queries:** select/read site type and capability profile; orchestrate approved site-type migration.
- **Events:** site-type change events require versioned contract before publication.
- **Dependencies:** Subscription for entitlement checks; Identity for Owner approval; Scheduling for availability; Website Builder for presentation.
- **Authorization:** sensitive site-type changes are Owner-controlled and tenant-scoped.
- **Evidence:** site-type/capability profile and migration foundations exist under Settings transitional code.
- **Tests:** Site-type profile and migration tests exist; full downgrade/reconciliation acceptance is not claimed.
- **Excludes:** subscription billing/entitlement source of truth and website composition.

### 5. Commerce
- **Purpose:** sell goods/services and coordinate checkout.
- **Owns:** carts, orders, order lines, pricing application and checkout orchestration.
- **Invariants:** confirmed orders are immutable except explicit correction/refund flows; totals are derived from lines and applied pricing.
- **Commands / Queries:** cart, quote/price, checkout, order lifecycle; not yet implemented.
- **Events:** order lifecycle contracts to be defined with first vertical slice.
- **Dependencies:** CRM customer identity, Inventory availability, Payment authorization, Logistics fulfillment, Subscription capabilities.
- **Authorization:** buyer/merchant policies through Identity; server-side account isolation.
- **Evidence:** no complete Commerce module or vertical slice evidenced.
- **Tests:** No Commerce-specific automated acceptance suite is evidenced.
- **Excludes:** inventory stock ledger, payment settlement ledger, shipment execution.

### 6. CRM
- **Purpose:** maintain customer and business-party relationships.
- **Owns:** parties, organizations, contacts, leads, customer records, segments and relationship history.
- **Invariants:** party identity is stable; relationship roles are explicit; consent and data access are audited.
- **Commands / Queries:** party/contact/lead lifecycle and segmentation; not yet implemented.
- **Events:** party/customer lifecycle contracts to be defined.
- **Dependencies:** Identity for actor authorization; Commerce for order references; Messaging for communications.
- **Authorization:** tenant-scoped CRM permissions.
- **Evidence:** business profile persistence currently resides in Settings transitional code and is logically assigned to CRM; full CRM not implemented.
- **Tests:** No CRM-specific automated acceptance suite is evidenced.
- **Excludes:** login identity, order ledger and message delivery.

### 7. Inventory
- **Purpose:** control stock and product availability.
- **Owns:** stock items, stock locations, balances, reservations, adjustments and measurement-unit profiles.
- **Invariants:** reservations cannot make available stock negative; every stock change is traceable; unit conversions are explicit.
- **Commands / Queries:** receive, adjust, reserve, release and query availability; not yet implemented.
- **Events:** stock reserved/released/adjusted contracts to be defined.
- **Dependencies:** Commerce for demand; Logistics for fulfillment movements; Scheduling only for time-window constraints.
- **Authorization:** inventory-specific permissions through Identity.
- **Evidence:** measurement-unit profile currently exists in Settings transitional code; stock ledger not evidenced.
- **Tests:** No Inventory stock-ledger acceptance suite is evidenced; measurement-unit primitives have focused tests.
- **Excludes:** order ownership and shipment status.

### 8. Logistics
- **Purpose:** fulfill and deliver orders.
- **Owns:** shipments, fulfillment tasks, dispatch, carrier handoff and delivery status.
- **Invariants:** fulfillment references an order by ID; shipment state transitions are validated; delivery evidence is auditable.
- **Commands / Queries:** create/dispatch/track/cancel shipment; not yet implemented.
- **Events:** shipment dispatched/delivered/failed contracts to be defined.
- **Dependencies:** Commerce order identity, Inventory reservation/stock contracts, Integration carrier adapters.
- **Authorization:** logistics operator permissions through Identity.
- **Evidence:** no Logistics module/vertical slice evidenced.
- **Tests:** No Logistics-specific automated acceptance suite is evidenced.
- **Excludes:** stock source of truth, order pricing and carrier credentials.

### 9. Business Rules
- **Purpose:** evaluate declarative business rules through explicit contracts.
- **Owns:** rule definitions, versions, conditions, evaluation metadata and rule audit.
- **Invariants:** deterministic evaluation for a given version/input; no arbitrary code execution; rule changes are versioned.
- **Commands / Queries:** validate, publish, evaluate and retire rules; not yet implemented.
- **Events:** rule published/retired contracts to be defined.
- **Dependencies:** consumers invoke rules through contracts; no direct cross-context table access.
- **Authorization:** rule authoring/evaluation permissions through Identity.
- **Evidence:** no dedicated module evidenced.
- **Tests:** No Business Rules-specific automated acceptance suite is evidenced.
- **Excludes:** workflow orchestration and automation scheduling.

### 10. Workflow
- **Purpose:** model and execute explicit business processes and state machines.
- **Owns:** workflow definitions, versions, executions, tasks and state transitions.
- **Invariants:** transitions follow a versioned graph; each transition is idempotent; execution history is append-only.
- **Commands / Queries:** design, start, advance, suspend, resume and cancel workflow.
- **Events:** workflow lifecycle contracts to be defined.
- **Dependencies:** Business Rules for decisions; Automation for triggers; other Contexts only through contracts.
- **Authorization:** workflow design and execution permissions through Identity.
- **Evidence:** no complete Workflow module evidenced.
- **Tests:** No Workflow-specific automated acceptance suite is evidenced.
- **Excludes:** owning the business records a workflow coordinates.

### 11. Automation
- **Purpose:** run trigger-based cross-context actions under explicit policies.
- **Owns:** triggers, flow definitions, run state, retry policy and automation audit.
- **Invariants:** actions are permission-gated and idempotent; no arbitrary SQL; each step has bounded retry/error semantics.
- **Commands / Queries:** configure trigger/flow, execute, retry, pause and inspect run.
- **Events:** consumes versioned events; emits automation execution facts once implemented.
- **Dependencies:** Integration/Event Bus, Workflow and contracts of target Contexts.
- **Authorization:** automation runs with explicit delegated permissions, never unrestricted Owner impersonation.
- **Evidence:** tenant-scoped campaign definition and lifecycle API; trigger, audience, channel and message snapshots; versioned edits and idempotent scheduled-run persistence are established. Trigger evaluation, audience resolution, dispatch and retry workers remain subsequent implementation slices.
- **Tests:** Campaign API tests cover Owner/Super Admin boundary, tenant isolation, activation/pause lifecycle and version increments. End-to-end scheduled delivery is not yet evidenced.
- **Excludes:** source records and generic queue transport.

### 12. Payment
- **Purpose:** authorize, capture, refund and reconcile financial transactions.
- **Owns:** payment intents, provider references, transaction records, refunds and reconciliation.
- **Invariants:** financial entries are immutable; idempotency key required; amount/currency validated; secrets never exposed.
- **Commands / Queries:** initiate, confirm, capture, refund and reconcile.
- **Events:** payment authorized/captured/failed/refunded contracts to be defined.
- **Dependencies:** Commerce order identity; Integration provider adapters; Subscription billing references.
- **Authorization:** finance permissions through Identity; strict audit.
- **Evidence:** no Payment module/vertical slice evidenced.
- **Tests:** No Payment-specific automated acceptance suite is evidenced.
- **Excludes:** order pricing and subscription plan definitions.

### 13. Document
- **Purpose:** generate and manage business documents.
- **Owns:** document templates, generated document records, rendering metadata and document lifecycle.
- **Invariants:** template versions are immutable once used; generated artifacts have provenance and access policy.
- **Commands / Queries:** template CRUD, generate, render, retrieve and archive.
- **Events:** document generated/failed contracts to be defined.
- **Dependencies:** CRM, Commerce, Identity and Asset via contracts.
- **Authorization:** document-type and record-level permissions through Identity.
- **Evidence:** no Document module evidenced.
- **Tests:** No Document-specific automated acceptance suite is evidenced.
- **Excludes:** media library ownership and source business records.

### 14. Notification
- **Purpose:** deliver system notifications according to user/account preferences.
- **Owns:** notification templates, preferences, database notification records, delivery policy, channel dispatch and delivery history.
- **Invariants:** recipient/tenant validated; retries are idempotent; delivery outcome is recorded; secrets are protected.
- **Commands / Queries:** manage templates/preferences and dispatch notifications.
- **Events:** consumes domain facts; notification-specific events to be versioned.
- **Dependencies:** Integration for provider adapters; Identity for recipients/preferences; Messaging only where a conversation is created.
- **Authorization:** template/policy management through Identity; user preference ownership is enforced.
- **Evidence:** database notification and delivery-policy persistence exists; full template lifecycle and channel dispatcher not evidenced.
- **Tests:** Delivery-policy infrastructure tests do not establish full notification-template/channel acceptance.
- **Excludes:** conversation/message history and generic Outbox transport.

### 15. Messaging
- **Purpose:** manage human/business conversations and messages.
- **Owns:** conversations, messages, participants, channel identities and message status.
- **Invariants:** message order is stable per conversation; sender/participant permissions enforced; delivery state is separate from message content.
- **Commands / Queries:** open conversation, send, receive, assign, archive and search.
- **Events:** message sent/received contracts to be defined.
- **Dependencies:** CRM, Identity, Notification and Integration.
- **Authorization:** participant and operator access through Identity.
- **Evidence:** no Messaging module evidenced.
- **Tests:** No Messaging-specific automated acceptance suite is evidenced.
- **Excludes:** notification template dispatch and provider credentials.

### 16. Asset
- **Purpose:** manage binary media and file assets for the site and its users.
- **Owns:** site/user libraries, folders, assets, versions, derivatives, usage, watermarks, retention and media audit.
- **Invariants:** Site and User libraries are isolated; installation and owner checks precede mutation; originals and versions are preserved per policy; active usage blocks prohibited moves/deletes.
- **Commands / Queries:** upload, replace, crop, watermark, derive, transfer, restore, purge and inspect usage.
- **Events:** media lifecycle contracts must be versioned before cross-context publication.
- **Dependencies:** Identity for actors/permissions; Content and Website Builder through asset IDs/usage contracts; Platform storage runtime.
- **Authorization:** separate Site/User permission scopes and ownership checks.
- **Evidence:** substantial backend implementation and tests exist; frontend gallery and operational storage migration are outside Phase 1.
- **Tests:** Asset feature/unit tests cover library separation, ownership, versions, transfer, usage and media operations; frontend and operational storage migration are excluded.
- **Excludes:** editorial content and user identity records.

### 17. Search
- **Purpose:** index and query published/read-model data.
- **Owns:** search indexes, indexing cursors, query configuration and search telemetry.
- **Invariants:** indexes are rebuildable projections; source Context remains authoritative; only permitted/public data is indexed.
- **Commands / Queries:** index, update, delete, rebuild and query.
- **Events:** consumes publish/update/delete facts from source Contexts.
- **Dependencies:** Content, Commerce, CRM where authorized, Integration/search engine adapter.
- **Authorization:** public/private index scopes are enforced; private queries require Identity authorization.
- **Evidence:** no dedicated Search module evidenced.
- **Tests:** No Search-specific automated acceptance suite is evidenced.
- **Excludes:** source content/order/customer data.

### 18. Analytics
- **Purpose:** collect product/business events and produce metrics/reporting read models.
- **Owns:** tracking events, metric definitions, aggregation jobs and report projections.
- **Invariants:** event provenance/time is retained; aggregates are reproducible; sensitive data is minimized.
- **Commands / Queries:** ingest, aggregate, query and export analytics.
- **Events:** consumes permitted domain events; emits no source-of-truth business events.
- **Dependencies:** all participating Contexts through event contracts; Platform queue/storage.
- **Authorization:** report scope and export permissions through Identity.
- **Evidence:** no Analytics module evidenced.
- **Tests:** No Analytics-specific automated acceptance suite is evidenced.
- **Excludes:** source transactions and audit authority.

### 19. AI Operations
- **Purpose:** execute AI-assisted operations as a permission-controlled actor.
- **Owns:** agent runtime sessions, prompts/configuration, tool grants, execution traces and AI audit trail.
- **Invariants:** no unrestricted database access or arbitrary SQL; every tool action is permission-checked and auditable; human approval required for protected operations.
- **Commands / Queries:** plan, invoke approved tools, request approval, execute and record outcomes.
- **Events:** AI action requested/approved/completed contracts to be defined.
- **Dependencies:** Identity authorization and public application contracts of target Contexts.
- **Authorization:** explicit delegated actor and capability scope; never bypasses Owner/permission rules.
- **Evidence:** product/architecture intent exists; dedicated runtime not evidenced.
- **Tests:** No AI Operations-specific automated acceptance suite is evidenced.
- **Excludes:** direct ownership of data operated on by an agent.

### 20. Scheduling
- **Purpose:** manage calendars, availability, appointments, bookings and operating time.
- **Owns:** calendars, availability windows, appointments, bookings, operating hours, holidays, site timezone/calendar settings and service locations.
- **Invariants:** time is stored/interpreted with explicit timezone; overlapping capacity rules are enforced; booking transitions are auditable.
- **Commands / Queries:** configure availability, book, reschedule, cancel and query slots.
- **Events:** appointment booked/rescheduled/cancelled contracts to be defined.
- **Dependencies:** Experience for service configuration; CRM for party identity; Payment when booking requires payment; Logistics may reference location IDs.
- **Authorization:** calendar/booking permissions through Identity.
- **Evidence:** supporting location/hour/holiday/time primitives currently live under Settings; complete booking lifecycle is not evidenced.
- **Tests:** Time/location/settings primitives have focused tests; no booking lifecycle acceptance suite is evidenced.
- **Excludes:** stock and shipment state.

### 21. Integration
- **Purpose:** connect Arshida to external providers and manage inbound/outbound integration lifecycle.
- **Owns:** provider connectors, webhook registrations, credentials references, external API clients, domain verification integration state, consumer receipts and delivery adapters.
- **Invariants:** credentials are secret-managed; inbound events are authenticated; consumers are idempotent; retries and failures are observable.
- **Commands / Queries:** connect/disconnect provider, receive webhook, dispatch outbound request and reconcile delivery.
- **Events:** consumes/publishes versioned integration facts; Event Bus transport itself is Platform Infrastructure.
- **Dependencies:** Platform Event Bus/Outbox; provider-specific domain Contexts.
- **Authorization:** integration management is restricted through Identity; secrets are never serialized to clients.
- **Evidence:** integration delivery/consumer infrastructure and Content → URL consumer exist; broad third-party connector lifecycle is not evidenced.
- **Tests:** Outbox, delivery, consumer receipt, ordering and Content-to-URL integration tests exist; broad provider-connector acceptance is not evidenced.
- **Excludes:** source domain records and generic Event Bus runtime.

### 22. Subscription
- **Purpose:** manage commercial plans, account subscriptions and feature entitlements.
- **Owns:** plans, subscriptions, subscription lifecycle, entitlement grants and billing linkage.
- **Invariants:** entitlement evaluation is server-side; billing state changes are auditable; downgrades cannot silently destroy protected data.
- **Commands / Queries:** plan selection, subscription renewal/cancel, entitlement evaluation and downgrade orchestration.
- **Events:** subscription activated/changed/expired contracts to be defined.
- **Dependencies:** Payment for billing transactions; Experience and other Contexts for capability enforcement; Identity for account owner.
- **Authorization:** Owner-controlled subscription changes; feature checks enforced server-side.
- **Evidence:** no Subscription domain module evidenced; capability profiles in Experience must not be mistaken for paid entitlement source of truth.
- **Tests:** No Subscription-specific automated acceptance suite is evidenced.
- **Excludes:** payment ledger and site experience configuration.

## 5. API/controller ownership map

The API route file contains 136 declared routes at the current audited revision. Ownership is assigned by handler responsibility, not URL prefix alone. Ownership is assigned by handler responsibility, not URL prefix alone.

| Controller | Owner | Route family |
|---|---|---|
| AuthenticationController, AccountController, UserController, UserManagementController, ResponsibilityController, SuperAdminController, OwnerPermissionController, PermissionCatalogController | Identity | `/auth/*`, `/user*`, `/account`, `/identity/*` |
| OtpGatewayController | Identity | `/identity/otp-gateways*` |
| AutomationCampaignController | Automation | `/automation/campaigns*` |
| ContentPageController, ContentCommentController | Content | `/content/pages*`, `/content/pages/*/comments`, `/content/comments*` |
| MediaLibraryController, MediaAdminController, MediaVersionController, MediaFolderController, MediaLibrarySettingsController, MediaTransferController, MediaBulkOperationsController, MediaUsageController, MediaImageOperationsController, MediaVideoOperationsController, MediaWatermarkPresetController | Asset | `/media/*`, `/public/media/*`, image/video crop, watermark, usage, version, folder and library settings |
| SiteMediaProcessingSettingsController | Asset | `/settings/media` media upload, conversion and processing policies |
| BusinessProfileController | CRM | `/business/profile` |
| SiteSettingsController, SiteTypeMigrationController | Experience | `/settings/site`, site-type migration |
| SiteIdentityController | Website Builder | `/settings/site/identity` |
| SiteDomainController | Integration | `/settings/site/domain` |
| SiteSeoController | Content | `/settings/site/seo` |
| SiteSitemapController, SiteUrlSettingsController | Website Builder | `/settings/site/sitemap`, `/settings/site/urls` |
| SiteRegionController | Experience | `/regions` |
| ManualReplicationController, ProcessingPolicyController | Integration | `/integrations/*` |

The route count is a snapshot of the audited `backend/routes/api.php`; route ownership must be updated whenever routes/controllers change. A controller namespace under `App/Http/Controllers/Settings` is not evidence that Settings owns the domain operation.

## 6. Job, command, event and migration ownership

### Jobs and scheduled commands
- `PrepareAutomationCampaignRun`, `DispatchDueAutomationCampaignRuns` → Automation; the job freezes the selected campaign version into a run snapshot, while the command dispatches due runs for preparation. This is not yet the final campaign delivery executor.
- `PurgeMediaAsset`, `PurgeMediaAssetVersion`, `CleanupMediaTransferSnapshot` → Asset.
- `ReconcileSiteTypeDowngrade` → Experience; it coordinates approved capability reconciliation and must call other Contexts through contracts.
- `event-bus:relay` command and `OutboxRelay` → Platform Infrastructure (transport/relay only).
- `MigrateMediaStorageCommand`, `CleanupMigratedMediaStorageSourcesCommand` → Asset; these operate only on Site/User media storage migration and guarded source cleanup.
- `RegenerateMediaDerivativesCommand` → Asset; it rebuilds derived image variants from verified Site/User media originals under the current media policy and never changes canonical originals.
- No Scheduler business booking job is claimed merely because Laravel Scheduler runs the relay command.

### Event contracts evidenced
- Content publishes page published/unpublished/deleted facts.
- The transitional URL adapter consumes Content lifecycle events through `SyncPublishedContentUrlIdentity` on behalf of Website Builder's routing capability.
- Outbox message/delivery and consumer receipt persistence are integration plumbing; the relay is Platform Infrastructure and consumer receipt/idempotency is Integration.
- Other event names and consumer relationships are not asserted as implemented without code/test evidence.

### Migration ownership rules
- Every migration is owned by the Context whose tables it creates/changes. A migration that also registers a key in `identity_permissions` is a coordinated schema change: the permission registry remains Identity-owned.
- Migration files remain centrally stored by Laravel convention. The table owner, not the migration filename or folder, determines the owning Context.
- Framework cache/queue schema is Platform Infrastructure.
- No Context may alter another Context's table through a runtime repository or cross-context join. Schema evolution that touches another owner's table requires an explicit coordinated migration plan and architecture review.

## 7. Boundary rules and acceptance tests

The following are binding:
1. A Context writes only its own tables.
2. Cross-context references are IDs; no cross-context Eloquent relationships, joins, or repository access.
3. Calls between Contexts use public application contracts; asynchronous propagation uses versioned events and idempotent consumers.
4. Controllers are transport adapters; they do not become domain owners.
5. Permission registry/assignment persistence is Identity-owned; domain Contexts declare their required permission keys through approved migrations.
6. Platform Infrastructure owns runtime plumbing, not business configuration.
7. Transitional `Settings` and `Url` roots must not be treated as additional Contexts or used as a permanent catch-all.

Phase 1 acceptance requires:
- canonical 22-context test passes;
- all 22 charters are present;
- current business table ownership has exactly one owner;
- all API controllers, jobs and commands have a declared owner;
- migration/table ownership register has no duplicate owners or unclassified domain tables;
- architecture tests prohibit forbidden cross-context persistence access and domain-layer framework dependencies;
- full CI (Pint, PHPStan, unit/feature tests, architecture tests) passes on the resulting commit.

**Not in Phase 1:** moving existing Settings/URL code, renaming tables, changing schemas/data, scaffolding missing Contexts, implementing all business features, deploying, or running production migrations.
