# Arshida Phase Status Register

> **Single-installation acceptance correction (2026-12-11):** The phase rows below are historical snapshots, not current proof of completion. Their tenant/account/membership descriptions and the October CI run predate the single-installation refactor. No current full test run has verified the conversion. Final acceptance remains open until all runtime tenant references are removed, migrations preserve data, Setup and Owner invariants are tested, and backend/frontend checks pass.

**Purpose:** One operational register for phase numbering, implementation evidence, acceptance criteria, and release gates.  
**Checked:** 2026-10-09  
**Repository:** `Lahooty/Arshid-gpt`, branch `backend`  
**Historical CI evidence:** [Run 37961935386](https://github.com/Lahooty/Arshid-gpt/actions/runs/37961935386) — success on an earlier revision. It does not verify the December single-installation changes.  
**Scope note:** Gates 1–3 are closed for the backend operations and identity/profile data that currently exist. This does not mean Arshida V1 is feature-complete or release-ready.

## Status vocabulary

- **Complete / closed for current scope:** exit criteria for the stated implemented scope have code, tests, and CI evidence.
- **Partial / open:** implementation exists, but at least one acceptance criterion remains unmet.
- **Planned:** listed in the roadmap without sufficient implementation evidence.
- **Unregistered / conflict:** the phase label is missing from the canonical roadmap or authoritative documents disagree. Do not silently infer completion.

A green CI run proves only the checks executed in that run. It does not prove that every planned business capability exists or that the product is release-ready.

## Canonical phase register

| Phase label | Scope / current stage | Status as of 2026-10-09 | Evidence | Exit / transition condition |
|---|---|---|---|---|
| Phase 0 | Repository structure, engineering docs, ADRs 0001–0007, Laravel 13 modular monolith, Docker, CI, module-boundary tooling | **Complete (documented)** | `docs/roadmap.md` Phase 0 checklist; green CI | Keep the foundation reproducible; architecture/scope changes require the ADR process |
| Phase 0+ | No canonical definition in `docs/roadmap.md` | **Unregistered — not safe to call complete** | No Phase 0+ section in the canonical roadmap | Decide whether 0+ is a real phase; define scope, evidence, and exit criteria before using the label |
| Phase 1 | Architectural validation slice: identity authorization foundation, PermissionReducer, tenant-aware persistence boundaries | **Implementation slice complete; Gate 1 closed for current registered routes** | `docs/authorization-operation-context-audit.md`; auth/session, forged-input, permission-denial, Owner/Super Admin, cross-account, and responsibility lifecycle tests; green CI | Every new sensitive handler must join the same route audit and positive/negative test standard before acceptance |
| Phase 1+ | URL identity, SEO slug/canonical, fallback 301 redirects, redirect history, tenant-scoped short links, metadata/indexability, sitemap/index | **Complete (documented)** | `docs/roadmap.md` Phase 1+ checklist and automated tests | Preserve URL and tenant-isolation tests; CMS, Website Builder, Commerce, CRM, AI, and advanced SEO automation are outside this phase |
| Phase 2A | Site Type & Capability Profiles: profile selection, validation, tenant-scoped persistence | **Accepted for profile scope** | `MASTER_CONTEXT.md`, `docs/roadmap.md`, six-type persistence tests, invalid stored-profile tests, explicit/idempotent reservation enablement, tenant-isolation tests; CI passed | Migration reconciliation is a separate Gate 2 scope; acceptance of profiles does not imply business modules exist |
| Phase 2 | Core operating loop: CRM, Commerce + Payment, Inventory + Logistics, Notification + Messaging | **Planned / not accepted as implemented** | Listed in `docs/roadmap.md`; no full end-to-end operating loop has been accepted | Deliver one vertical slice at a time with persisted behavior, contracts/events, authorization, failure handling, and tests |
| Phase 3 | Content, CMS/Website Builder, Experience, Scheduling, Asset, Document, Search | **Planned / not release-accepted** | Listed in `docs/roadmap.md`; frontend and public-web implementations remain outstanding | Demonstrate the agreed V1 content/page lifecycle, rendering, scheduling/media/document/search flows |
| Phase 4 | Analytics, Business Rules + Workflow, Automation, AI Copilot | **Planned** | Listed in `docs/roadmap.md` with unchecked items | Use explicit contracts and the same authorization/audit rules; pass capability-specific tests |
| Phase 5 | Integrations, subscriptions, public-web read models + Next.js site, production hardening/observability/backup/DR | **Planned** | Listed in `docs/roadmap.md` with unchecked items | Verify integrations, subscriptions, public read models, deployment, observability, backup/restore, and disaster recovery before release |

## Cross-phase release gates

These gates are mandatory acceptance work and are distinct from the numbered implementation phases.

| Gate | Scope | Status | Evidence / limitation |
|---|---|---|---|
| Gate 1 — Backend security audit | Route/handler authorization, trusted account/member context, positive and negative access tests | **Closed for current registered backend routes** | `docs/authorization-operation-context-audit.md` contains the route-by-route matrix. CI covers session login/logout, forged profile fields, denied permission-protected routes, owner-only delegation visibility, cross-account Super Admin listing, responsibility approval/rejection/revocation, and migration authorization. Business handlers not registered yet are explicitly not treated as delivered features. |
| Gate 2 — Site-type migration | All 30 directed transitions among Education, Service, Commerce, News, Personal, and Corporate | **Closed for current profile/identity data scope** | `SiteTypeMigrationMatrixTest` exercises all 30 paths and checks source-to-target profile persistence, active/inactive membership coverage, target group compatibility, role links, responsibility assignment state, direct permission overrides, SID changes, and processed/total counts. `SiteTypeMigrationAuthorizationTest` verifies Owner-only checkpoint retry and idempotent completion; `SiteTypeDowngradeMigrationTest` verifies duplicate requests are blocked. The migration does **not** claim to migrate product/order/learning data for business handlers that do not exist yet; those remain in Gate 4. |
| Gate 3 — Groups and responsibility templates | Group/template/permission matrix; codes 1290 and 1300; Owner/Super Admin invariants | **Closed** | Exact built-in template/permission matrix and catalog/registry tests; group policy tests across all six types; 1290 is Education-only; 1300 is the common low-privilege General Site Member; protected persisted Owner/Super Admin authority, deny precedence, expiry, separation of duties, and responsibility lifecycle tests pass. |
| Gate 4 — Real business capabilities by site type | Separate executable handlers from permission keys and documentation | **Open — first persisted CMS page slice added** | [Gate 4 business capability matrix](gate4-business-capability-matrix.md) records structured page admin CRUD with tenant-scoped persistence, central permission registration/enforcement, site capability gating, and positive/negative/cross-account tests. Public Next.js rendering, full CMS/Website Builder, and all other business verticals remain open. Permission keys alone do not count. |
| Gate 5 — Management UI | React + TypeScript + Vite + TanStack Query connected to verified APIs | **Open** | Management UI and acceptance journeys remain outstanding. |
| Gate 6 — Final acceptance/release | Full final-candidate CI, site-type acceptance, security, operations, and documentation | **Open** | No release-ready claim until Gate 4/5 scope, deployment/backup/restore, observability, runbooks, and final acceptance are complete. |

## Current project position

**What is actually done:** Phase 0, Phase 1 foundation, Phase 1+, Phase 2A profile scope, and Gates 1–3 for the backend handlers and identity/profile data that currently exist. The migration workflow now routes every directed site-type transition through durable, queued reconciliation and has automated coverage for all 30 transitions and recovery behavior.

**What is not done:** the business operating loop (Phase 2), content/CMS and public frontend work (Phase 3), intelligence/automation (Phase 4), platform scale-out (Phase 5), the management UI (Gate 5), and final release preparation (Gate 6). Gate 4 is the next implementation gate: audit each of the six site types and build real business capabilities rather than adding permission keys without handlers.

**Phase 0+ remains undefined.** Do not use it as a completion claim until it is formally registered.

## Documents used

- `MASTER_CONTEXT.md` — binding product and architecture decisions.
- `docs/roadmap.md` — implementation phases and release-critical gates.
- `docs/authorization-operation-context-audit.md` — route-by-route security matrix.
- `docs/site-type-capabilities.md` — single-site profile, group, migration, and recovery policy.
- `docs/access-responsibility-and-operations.md` — ownership, responsibility lifecycle, and permission semantics.
- `README.md` — current implementation limitations and technology stack.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
