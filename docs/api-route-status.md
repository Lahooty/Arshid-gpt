# API Route Status

> **Architecture correction (2026-12-11):** This route inventory contains historical tenant/account/membership descriptions from the prior architecture. They are superseded by ADR 0002. Do not treat tenant-scoped behavior or the old CI status as current acceptance evidence. Runtime routes must be audited against the single-installation model before release. — Arshida

**Branch:** `backend`  
**Review type:** Static route/controller/service trace against the current branch; not a claim that the security acceptance suite has passed.  
**Review date:** 2026-10-09  
**Scope:** Route inventory for `backend/routes/api.php`; member deletion was added on 2026-12-10 and awaits CI verification.

## Status legend

- **Scoped / baseline present:** Authentication or route permission is present and the handler derives the account from server-side membership; negative and adversarial tests are still required before acceptance.
- **Owner/service guard:** A controller or application service enforces an additional invariant; tests must prove the invariant and transaction behavior.
- **Partial / investigate:** A concrete ambiguity or gap was found in static review.
- **Public by design:** No authentication is configured; the endpoint returns public/reference data or is the login endpoint.

Do not interpret “baseline present” as “fully secure”. For these routes, no route is marked fully accepted until relevant negative tests and full CI are verified.

## Full route inventory

| # | Method and path | Handler | Current enforcement observed | Status / remaining verification |
|---:|---|---|---|---|
| 1 | `POST /api/v1/auth/login` | `AuthenticationController::login` | `guest`; credential validation; session regeneration after login | **Baseline present.** Test invalid credentials, session fixation, throttling, and login behavior for users without active account membership. |
| 2 | `POST /api/v1/auth/logout` | `AuthenticationController::logout` | `auth`; logout, session invalidation and CSRF token regeneration | **Baseline present.** Add authenticated/unauthenticated and session invalidation tests. |
| 3 | `GET /api/v1/user` | `UserController::show` | `auth`; returns the authenticated user and derived workspace | **Partial.** No active membership/account check in this handler; decide and test whether profile access remains valid for users without active membership. Review serialized user fields. |
| 4 | `PATCH /api/v1/user` | `UserController::update` | `auth`; validates name; updates authenticated user through `UpdateUserProfile` | **Baseline present.** Verify only the actor's profile can be changed and model serialization does not expose private fields. |
| 5 | `PATCH /api/v1/identity/users/{userId}/group` | `UserController::changeGroup` → `ChangeUserGroup` | `auth`; service requires persisted account Owner, active target membership, valid site-type group; protects Owner and Super Admin invariants; regenerates SID | **Owner/service guard.** Add negative tests for non-owner, cross-account/inactive target, Owner reassignment, forged group code and Super Admin bypass. |
| 6 | `PATCH /api/v1/identity/users/{userId}/role` | `UserManagementController::replaceMemberRole` → `ReplaceMembershipRole` | `auth` + `permission:identity.members.manage`; tenant-scoped active membership and role; immutable Owner and active Super Admin target guards; atomic per-membership replacement; activity log | **Pilot implementation.** Feature tests cover replacement, old-role permission removal, new-role permission grant, override/group preservation and cross-tenant role denial; full CI and operational verification pending. |
| 6 | `GET /api/v1/account` | `AccountController::show` | `auth`; derives account via `CurrentAccount`; database unique index now enforces one membership row per `user_id` | **Invariant implemented; verification pending.** Feature tests cover missing/ambiguous memberships and database uniqueness. Confirm the tests and full CI pass; review serialized account fields. |
| 7 | `GET /api/v1/settings/site-type-migration` | `SiteTypeMigrationController::show` | `auth`; controller requires persisted Owner identity and filters migration by account tenant | **Owner/service guard.** Test non-owner, absent account, and cross-account migration isolation. |
| 8 | `POST /api/v1/settings/site-type-migration/retry` | `SiteTypeMigrationController::retry` | `auth`; Owner-only; selects latest failed migration and attempts to mark it running before dispatch | **Partial.** Conditional update does not check affected-row count before dispatch. Add concurrency/idempotency handling and a test proving simultaneous retries cannot enqueue duplicate work. |
| 9 | `GET /api/v1/identity/responsibilities` | `ResponsibilityController::index` | `auth` + `permission:identity.responsibilities.view`; tenant derived server-side | **Scoped / baseline present.** Test permission denial, inactive membership and tenant isolation. |
| 10 | `POST /api/v1/identity/responsibilities` | `ResponsibilityController::store` → `ManageResponsibilities::create` | `auth` + `permission:identity.responsibilities.manage`; validates payload; service checks registered keys and blocks Owner-only permissions in responsibilities; transaction and audit record | **Scoped / baseline present.** Test unregistered keys, Owner-only grants, duplicate codes, invalid policy shapes, and unauthorized actor. |
| 11 | `GET /api/v1/identity/responsibility-templates` | `ResponsibilityController::templates` | `auth` + `permission:identity.responsibilities.view`; returns built-in templates and profiles | **Scoped / baseline present.** Verify all template keys are registered and templates are not accidentally mutable through this read endpoint. |
| 12 | `POST /api/v1/identity/responsibility-templates/{templateCode}` | `ResponsibilityController::storeTemplate` → `ManageResponsibilities::createFromTemplate` | `auth` + `permission:identity.responsibilities.manage`; constrained template code; service checks registry and Owner-only permissions | **Scoped / baseline present.** Test unknown template, attempted permission override, scope/constraint validation and duplicate code. |
| 13 | `GET /api/v1/identity/responsibility-audit-events` | `ResponsibilityController::audit` | `auth` + `permission:identity.responsibilities.view`; account tenant filter; limit bounded to 200 | **Scoped / baseline present.** Test cross-tenant isolation, pagination/limits and sensitive-field redaction. |
| 14 | `POST /api/v1/identity/users/{userId}/responsibilities` | `ResponsibilityController::assign` → `ManageResponsibilities::assign` | `auth` + `permission:identity.responsibilities.assign`; target membership and responsibility are tenant-scoped; new assignment starts pending; audit recorded | **Scoped / baseline present.** Test cross-account targets, inactive targets, duplicate/pending assignments, and that pending assignments never authorize. |
| 15 | `POST /api/v1/identity/responsibility-assignments/{assignmentId}/approve` | `ResponsibilityController::approve` → `ManageResponsibilities::approve` | `auth` + `permission:identity.responsibilities.approve`; tenant-scoped row locks; pending/active checks; self-approval denied; approver must be active member | **Scoped / baseline present.** Test unauthorized approver, self-approval, stale status, cross-tenant ID and concurrent approval. |
| 16 | `DELETE /api/v1/identity/responsibility-assignments/{assignmentId}` | `ResponsibilityController::revoke` → `ManageResponsibilities::revoke` | `auth` + `permission:identity.responsibilities.assign`; tenant-scoped assignment query; only pending/active assignments can be revoked; audit recorded | **Scoped / baseline present.** Verify permitted revoker policy, cross-tenant denial, concurrent revoke and immediate removal of effective grants. |
| 17 | `GET /api/v1/identity/super-admins` | `SuperAdminController::index` | `auth` + `permission:identity.responsibilities.view`; lists active Super Admins within current tenant | **Partial.** Confirm whether the general responsibility-view permission is intentionally sufficient to view Super Admin identities and emails; test tenant isolation and field minimization. |
| 18 | `POST /api/v1/identity/super-admins/{userId}` | `SuperAdminController::store` | `auth`; explicit persisted Owner check; active same-tenant target; Owner cannot be target; transaction, duplicate-active guard and authority audit; delegates workspace code change to guarded service | **Owner/service guard.** Test non-owner, inactive/cross-tenant target, duplicate assignment, transaction rollback, and that role/group codes alone never create authority. |
| 19 | `DELETE /api/v1/identity/super-admins/{userId}` | `SuperAdminController::destroy` | `auth`; explicit persisted Owner check; locks active assignment/target; revokes authority and restores safe prior workspace code; audit recorded | **Owner/service guard.** Test non-owner, missing/revoked assignment, rollback and preservation of Owner identity. |
| 20 | `GET /api/v1/identity/permissions/owner-only/{userId}` | `OwnerPermissionController::show` | `auth`; actor must resolve to an active account membership; target must be an active member; reads persisted Owner-only grant | **Partial.** No explicit Owner check or dedicated view permission; any active account member who can resolve the account may learn whether a target has the Owner-only grant. Confirm intended disclosure and restrict if not intended. |
| 21 | `PUT /api/v1/identity/permissions/owner-only/{userId}` | `OwnerPermissionController::update` | `auth`; explicit persisted Owner check; boolean validation; prevents delegated grant to Owner; target must be active member; transactional grant/revoke | **Owner/service guard.** Test non-owner, cross-tenant/inactive target, grant/revoke, immutable Owner and audit requirements. Current method does not write an explicit authority-audit event; confirm whether this operation must be audited. |
| 22 | `GET /api/v1/business/profile` | `BusinessProfileController::show` | `auth` + `permission:business.profile.view`; tenant derived from account; requires commerce capability | **Scoped / baseline present.** Test wrong site type, missing permission, tenant isolation and profile field exposure. |
| 23 | `PATCH /api/v1/business/profile` | `BusinessProfileController::update` | `auth` + `permission:business.profile.update`; tenant derived from account; commerce capability; validates and reconstructs profile domain object | **Scoped / baseline present.** Test wrong site type, partial update semantics, invalid data and cross-account isolation. |
| 24 | `GET /api/v1/settings/site` | `SiteSettingsController::show` | `auth` + `permission:settings.site.view`; tenant derived server-side | **Scoped / baseline present.** Test permission denial and account isolation. |
| 25 | `PATCH /api/v1/settings/site` | `SiteSettingsController::update` | `auth` + `permission:settings.site.update`; separate registered permission check for type change; Owner-only downgrade/migration confirmation; blocks concurrent running/failed migration; validates localization | **Partial.** Retry/update concurrency needs tests; verify delegated site-type changes cannot downgrade capabilities and that all fundamental-change approval/notification rules are met. |
| 26 | `GET /api/v1/settings/site/identity` | `SiteIdentityController::show` | `auth` + `permission:settings.site.view`; tenant derived server-side | **Scoped / baseline present.** Test read permission and tenant isolation. |
| 27 | `PATCH /api/v1/settings/site/identity` | `SiteIdentityController::update` | `auth` + `permission:settings.site.update`; validates and merges fields into the stored identity | **Partial.** The route permission is account-level; verify whether changing maintenance status/message or other fundamental identity fields needs Owner approval and notification. Test mass-assignment and cross-account isolation. |
| 28 | `GET /api/v1/settings/site/domain` | `SiteDomainController::show` | `auth` + `permission:settings.site.view`; tenant derived server-side | **Scoped / baseline present.** Verify verification-token secrecy/redaction and tenant isolation. |
| 29 | `PATCH /api/v1/settings/site/domain` | `SiteDomainController::update` | `auth` + `permission:settings.site.update`; validated values merged with current domain record | **Partial.** Review whether domain verification token is exposed or writable by users with generic site-settings permission; test primary-domain invariants and tenant isolation. |
| 30 | `GET /api/v1/settings/site/seo` | `SiteSeoController::show` | `auth` + `permission:settings.site.view`; tenant derived server-side | **Scoped / baseline present.** Test permission denial and tenant isolation. |
| 31 | `PATCH /api/v1/settings/site/seo` | `SiteSeoController::update` | `auth` + `permission:settings.site.update`; validates and merges SEO settings | **Scoped / baseline present.** Test invalid URL/field values, partial update semantics and tenant isolation. |
| 32 | `GET /api/v1/settings/site/sitemap` | `SiteSitemapController::show` | `auth` + `permission:settings.site.view`; tenant derived server-side | **Scoped / baseline present.** Test permission denial and tenant isolation. |
| 33 | `PATCH /api/v1/settings/site/sitemap` | `SiteSitemapController::update` | `auth` + `permission:settings.site.update`; validates bounds and enumerated frequency | **Scoped / baseline present.** Test invalid bounds, partial update semantics and tenant isolation. |
| 34 | `GET /api/v1/settings/site/urls` | `SiteUrlSettingsController::show` | `auth` + `permission:settings.site.view`; commerce-only URL patterns are filtered by site capability | **Scoped / baseline present.** Test capability filtering and tenant isolation. |
| 35 | `PATCH /api/v1/settings/site/urls` | `SiteUrlSettingsController::update` | `auth` + `permission:settings.site.update`; validates pattern keys, blocks commerce patterns on non-commerce sites and validates the domain object | **Scoped / baseline present.** Test malformed patterns, capability downgrade and cross-account writes. |
| 36 | `GET /api/v1/regions` | `SiteRegionController::index` | Public; validates country code, page and page size; returns region reference data | **Public by design.** Test invalid country codes, bounded page size and stable response shape. |

| 37 | `GET /api/v1/identity/users` | `UserController::index` | `auth` + `permission:identity.members.view`; account tenant derived through `CurrentAccount`; bounded pagination; explicit safe-field selection | **New endpoint; verification pending.** Tests cover cross-account isolation, inactive memberships, permission denial, authentication and page-size bounds; confirm latest CI before acceptance. |

## Cross-route findings

1. **Single-account identity invariant:** the latest migration adds a unique index on `identity_memberships.user_id`, including inactive membership rows, so one identity cannot be linked to a second account during its lifetime. Existing duplicates cause the migration to stop without deleting data. `CurrentAccount::forUser()` also fails closed when active membership resolution is missing or ambiguous. Feature tests have been committed; their execution and CI result still need confirmation. Do not trust a client-supplied tenant ID.
2. **Migration retry race:** current implementation checks the conditional update affected-row count and returns 409 if the failed migration was already claimed; `SiteTypeMigrationAuthorizationTest` covers Owner-only retry and idempotent recovery. Keep this behavior covered by the full CI suite.
3. **Owner-only permission disclosure:** current GET behavior restricts visibility to the persisted Owner or the target member; `OwnerOnlyAuthorizationTest` covers this boundary. Keep this test in the security suite.
4. **Owner-only grant audit:** the PUT endpoint performs a sensitive authority change but does not visibly write an explicit authority audit event in this controller.
5. **Settings sensitivity:** generic `settings.site.update` covers site identity/domain changes as well as ordinary preferences. Review verification secrets, maintenance mode, fundamental-change approval, and Owner notifications as separate invariants.
6. **Missing resource-specific business handlers:** permission keys for orders, products, inventory, shipments, learning and other domains are not evidence that those API handlers exist. They are outside the current route inventory unless a route and executable handler are added.
7. **Trusted authorization context:** `EnsurePermission` reads `authorization_context` from server-side request attributes, but none of the currently inspected resource-specific routes demonstrates a complete resource-loading/context-building pipeline. Existing settings endpoints are primarily account-scoped; business operations requiring row-level ownership, amount, status or assignment context still need handler-level implementation and tests.

## Completion criteria

- [x] All 36 routes in `backend/routes/api.php` inventoried.
- [x] Controller and service enforcement recorded for each route.
- [x] Concrete review findings separated from unverified test requirements.
- [ ] Verify the single-account unique-index migration and new identity invariant tests pass in CI.
- [ ] Make migration retry transition concurrency-safe and test it.
- [ ] Decide/restrict Owner-only grant disclosure and add explicit audit coverage.
- [ ] Finish route-specific negative tests: anonymous, inactive membership, cross-account, forged client fields, denied operation and no-mutation assertions.
- [ ] Run Pint, PHPStan, unit/feature tests and verify the GitHub Actions run before marking any route accepted.

**Acceptance rule:** This document is a route-status baseline, not a security sign-off. Do not mark the audit complete based solely on authentication middleware or a green general CI run.


## User management slice (2026-10-11)

The following Identity API routes were added to the backend branch and are protected by registered permission middleware. They are implemented but not yet CI-verified on the current branch tip.

| Method | Route | Permission | Purpose |
|---|---|---|---|
| GET | /api/v1/identity/permissions | identity.roles.view | Read the registered permission catalogue |
| GET / POST | /api/v1/identity/roles | identity.roles.view / identity.roles.manage | List roles and create a role |
| PATCH | /api/v1/identity/roles/{roleId} | identity.roles.manage | Update role name and permission effects |
| GET / POST | /api/v1/identity/groups | identity.groups.view / identity.groups.manage | List groups and create a group |
| POST / DELETE | /api/v1/identity/groups/{groupId}/members[/{userId}] | identity.groups.manage | Add/remove an account member from a group |
| GET / POST | /api/v1/identity/invitations | identity.invitations.view / identity.members.create | List invitations and create a hashed-token invitation |
| DELETE | /api/v1/identity/invitations/{invitationId} | identity.invitations.manage | Revoke a pending invitation |
| GET | /api/v1/identity/activity | identity.activity.view | Read account-scoped audit events |
| GET / PATCH | /api/v1/identity/settings | identity.settings.view / identity.settings.manage | Read and persist user policy settings |
| DELETE | /api/v1/identity/users/{userId} | identity.members.delete | Retain identity/history, revoke access, and transfer supported content ownership to Owner |
| GET | /api/v1/content/pages/{pageId}/ownership-history | content.pages.view | Read tenant-scoped ownership history with previous owner, new owner, actor and timestamps | 
| POST | /api/v1/content/pages/{pageId}/ownership | content.pages.ownership.transfer | Independently transfer current page ownership to another active member; preserve original authorship and append ownership history |

The member directory also supports q, status, group_code, role_id, joined_from, joined_to, sort, direction, and capped per_page filters. Role-based filtering includes the current account's role scope.

**Known limits:** invitation creation currently returns a one-time token for manual copying; automated email delivery and public invitation acceptance/account activation are not yet wired. Registration/email/mobile verification settings are persisted, but enforcement in a registration lifecycle is not yet complete. These endpoints require feature tests for owner/member allow/deny and cross-account isolation plus a green CI run before release sign-off.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
