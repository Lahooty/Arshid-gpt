# Roadmap

Delivery plan for Arshida. Sequencing follows rules 19–20: validate the architecture with vertical slices before scaling out; V1 is a modular monolith.

> Current phase status and acceptance evidence: see [Phase Status Register](phase-status-register.md). This register distinguishes checked implementation items from cross-phase release gates and records unresolved document conflicts.

## Release-critical execution sequence

The following order is the agreed priority sequence for work before declaring the product ready for acceptance or release. These are completion gates, not claims that the work is already done. Track evidence in code, tests, and CI; update each item only after verification.

### Gate 1 — Complete backend security audit

- [x] Inventory every API route, controller, handler, and sensitive application operation (see `docs/authorization-operation-context-audit.md` route-by-route matrix).
- [x] Verify the actual authorization check and policy for each registered operation; permission-key existence is not treated as proof of enforcement.
- [x] Verify server-derived account/member context, target membership scope, lifecycle state, ownership and separation-of-duties checks for the existing handlers.
- [x] Add negative tests for forged request context, cross-account access, unauthorized ownership, ungranted permission routes, pending/inactive assignments, and approval/rejection/revocation wherever applicable.
- [x] Fix the two architecture-boundary tests previously reported as risky with zero assertions; both now execute real checks (CI: 2 tests, 168 assertions).
- [x] Record operations whose business handlers do not exist as not implemented; permission keys alone do not count as delivered features.

**Exit criteria:** the route-by-route audit and positive/negative test evidence cover every currently registered sensitive backend operation. Future business handlers remain subject to the same gate before they can be called implemented.

**Evidence:** `docs/authorization-operation-context-audit.md`; `SensitiveRouteAuthorizationTest`; `AuthenticationSecurityTest`; `UserProfileSecurityTest`; `ResponsibilityApprovalSecurityTest`; `SuperAdminAuthorityTest`; `OwnerOnlyAuthorizationTest`; `SiteTypeMigrationAuthorizationTest`; `BusinessProfileApiTest`; `ProtectedSiteSettingsAuthorizationTest`.

### Gate 2 — Complete and verify site-type migration

- [x] Validate all 30 directed migrations between the six site types: Education, Service, Commerce, News, Personal, and Corporate (each type to the other five).
- [x] Verify active and inactive memberships, primary groups, role links, responsibility assignments, direct permission overrides, SID changes, and profile persistence are reconciled under the destination group policy.
- [x] Verify destination capability/profile, group availability, and site-specific constraints.
- [x] Test failed migration recovery from a stored checkpoint, retry claim/locking, completed-job idempotency, and duplicate-request prevention.
- [x] Define success as verified reconciliation: the target profile is saved only after membership counts and destination group compatibility checks pass.

**Exit criteria:** automated tests exercise all 30 directed transitions and verify identity/profile/security invariants. Business-data migration is not claimed for product/order/learning handlers that do not yet exist; those features remain in Gate 4.

**Evidence:** `backend/tests/Feature/Identity/SiteTypeMigrationMatrixTest.php`, `SiteTypeMigrationAuthorizationTest.php`, `backend/tests/Feature/SiteTypeDowngradeMigrationTest.php`, and `docs/site-type-capabilities.md`.

### Gate 3 — Stabilize groups and responsibility templates

- [x] Reconcile group codes and all built-in responsibility templates against the canonical source and permission registry (exact matrix/catalog/registry tests).
- [x] Verify Group 1300 is the minimal General Site Member template available consistently across all six site types, subject to each site's capabilities.
- [x] Verify Group 1290 is the education class scheduling/management responsibility and is not treated as a universal group for unrelated site types.
- [x] Verify Owner and Super Admin authority is sourced from protected persisted records, not group codes or client input.
- [x] Test assignment, approval, rejection, revocation, expiration, pending state, and separation of duties.
- [x] Verify that only active, approved responsibility assignments affect effective permissions and that deny precedence is preserved.

**Exit criteria:** exact matrix/registry consistency tests and lifecycle/security tests pass; documented behavior matches implementation.

### Gate 4 — Complete real business capabilities for each site type

- [x] Record an evidence-backed baseline for the six site types and separate current platform foundations from actual business handlers ([Gate 4 acceptance matrix](gate4-business-capability-matrix.md)).
- [ ] Audit the full repository for each site type: Education, Service, Commerce, News, Personal, and Corporate.
- [ ] For each type, separate delivered handlers and end-to-end tests from permission keys, design notes, and documentation-only entries.
- [ ] Implement and secure the business operations required for the agreed V1 scope; do not count a permission definition as a working feature.
- [ ] Verify account/site capability boundaries and prevent unsupported features from being exposed or invoked.
- [ ] Maintain and update the per-site-type acceptance matrix with code, persistence, authorization, and test evidence.

**Exit criteria:** every V1 capability has an executable path, persisted behavior, authorization, and appropriate tests—or is explicitly excluded from V1.

**Current status:** OPEN. The initial route-level audit found platform foundations (identity, site settings, SEO/URL, and business profile) but no registered business CRUD handlers for CMS content, commerce, CRM, inventory, logistics, service operations, education operations, or news editorial workflows. See the matrix for limitations; this is an initial route audit, not final full-repository sign-off.

### Gate 5 — Build the management UI and connect it to the backend

- [ ] Implement the admin UI using React, TypeScript, Vite, and TanStack Query.
- [ ] Build and connect the required member, group/responsibility, approval, site settings, and migration flows to existing verified APIs.
- [ ] Show loading, empty, validation, authorization, and server-error states.
- [ ] Test core user journeys and ensure UI controls do not replace server-side authorization.

**Exit criteria:** agreed management journeys work against real API endpoints, with frontend checks and integration/acceptance tests passing.

### Gate 6 — Final acceptance and release preparation

- [ ] Run the full CI suite on the final candidate commit, including migrations, Pint, PHPStan, unit/feature tests, and architecture boundaries.
- [ ] Run end-to-end acceptance tests for each supported site type and the 30 migration routes.
- [ ] Review security controls, secrets handling, logging/audit events, rate limiting, and error responses.
- [ ] Verify backup/restore, migration recovery, deployment configuration, observability, and operational runbooks for the target release.
- [ ] Confirm documentation matches actual implementation and record known limitations.
- [ ] Release only when all mandatory acceptance gates pass; otherwise document the blocker and do not label the product release-ready.

**Exit criteria:** a reproducible green validation run, signed-off acceptance evidence, documented operational recovery, and no unresolved release-blocking security or data-integrity issue.

## Existing implementation roadmap

## Phase 0 — Foundation

- [x] Repository structure and engineering documentation
- [x] Architecture decisions ADRs 0001–0007
- [x] Laravel 13 modular monolith skeleton
- [x] Docker dev environment
- [x] GitHub Actions CI
- [x] Module boundary enforcement tooling

## Phase 1 — Architectural validation slice

- [x] Identity authorization foundation and PermissionReducer
- [x] Tenant-aware persistence boundaries for the implemented slice
- [x] CI green with architecture/boundary validation

## Phase 1+ — URL, Short Link, SEO, Sitemap and Redirect foundation

- [x] Immutable public URL identity with stable ULID
- [x] SEO slug and canonical URL generation
- [x] Fallback URL to canonical 301 redirect
- [x] Redirect history with conflict protection
- [x] Tenant-scoped short links with collision-safe allocation
- [x] Reusable SEO metadata and indexability foundation
- [x] Canonical/indexable sitemap generation with lastmod
- [x] Sitemap index partitioned by content type
- [x] Automated tests for identity, redirects, short links, sitemap and tenant isolation

Phase 1+ deliberately does not implement CMS, Website Builder, Commerce, CRM, AI, or advanced SEO automation.

## Phase 2A — Site Type & Capability Profiles

- [x] Site type model and capability-profile decision recorded in ADR 0008
- [x] Core content baseline defined for personal/corporate sites
- [x] Commerce/service/education capability boundaries defined
- [x] Education contextual Student/Instructor position-switching model defined
- [x] Commerce measurement pricing, coupons, tax, shipping, payment, order and notification requirements defined
- [x] Implement profile selection and tenant-scoped persistence
- [x] Implement capability profile application service
- [x] Add domain/application unit coverage
- [x] Validate all six site-type profiles, stored capability invariants, optional reservation enablement, and tenant isolation

## Phase 2 — Core operating loop

1. CRM (parties, relationships)
2. Commerce + Payment (orders, checkout, payment intents)
3. Inventory + Logistics (stock, reservations, shipments)
4. Notification + Messaging (templates, dispatch, conversations)

## Phase 3 — Content, Website Builder, Experience, Scheduling, Asset, Document, Search

Content lifecycle, CMS + Website Builder V1, experiential offerings, calendars/bookings, media assets, document generation, and search projections.

## Phase 4 — Intelligence and automation

- [ ] Analytics
- [ ] Business Rules + Workflow
- [ ] Automation
- [ ] AI Copilot

## Phase 5 — Platform scale-out

- [ ] Integration
- [ ] Subscription
- [ ] Public-web read models + Next.js site
- [ ] Production hardening, observability, backup/DR runbooks
