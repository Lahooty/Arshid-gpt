# Authorization Operation Context Audit

> **Superseded acceptance record (2026-12-11):** This matrix documents the former account/tenant/membership architecture and its historical CI evidence. It is not a current security sign-off for the single-installation refactor. Re-audit every registered route after runtime tenant removal; current tests and CI have not yet verified that conversion.

**Status:** Gate 1 complete for every currently registered backend route and implemented sensitive operation, based on the route-by-route matrix and linked positive/negative tests. This approval does not claim that unimplemented business handlers exist or are secured.
**Branch:** `backend`
**Historical CI candidate:** `0267f332a6f703f9b5e4dc25422dd05fd1704af1` (CI run `37961935386` predates the single-installation conversion and is not current acceptance evidence).
**Recently verified security coverage:** assignment requester cannot approve their own responsibility assignment; inactive membership blocks approval; assignments cannot be approved across accounts; revoked assignments no longer grant permissions; pending assignments can be rejected with persisted reviewer/time and audit history; requesters cannot reject their own assignments and cross-account rejection is denied; responsibility expiry constraints deny at the expiry boundary and fail closed on malformed dates; protected site settings enforce view/update separation; only the Owner can grant or revoke the owner-only site-type-change delegation. The two formerly risky architecture tests now perform real source checks and no longer report zero assertions.
**Scope boundary:** no product/order/finance/inventory/logistics/content/learning/integration business handlers are registered yet. Their permission keys remain definitions only and are excluded from Gate 1's implemented-handler sign-off; each such handler must satisfy this audit and its contextual tests before it is treated as delivered.

## 1. Non-negotiable rules

1. Installation ownership comes only from persisted `identity_site_owner.user_id`; group codes and user input cannot establish ownership.
2. Super Admin is a separately persisted, Owner-approved authority assignment. Group code `1010` alone is not authority.
3. Group codes select workspaces/classifications; they do not grant permissions by themselves.
4. The account's active membership, permission assignments, role/group relations, responsibility assignments, and resource data must be read from the server-side source of truth.
5. A request parameter, hidden field, header, or client JSON value must never establish resource ownership, assignment, amount, discount, status, tenant/account, or authorization scope.
6. Unknown permission keys are now checked against `identity_permissions` before Owner, Super Admin, or `grants_all_permissions` shortcuts. The guard and unit-test cases are committed to `backend` and verified by CI run `37948738322`. Malformed policies, missing required context, inactive memberships, and cross-account resources must still fail closed.
7. Owner-only capabilities and approval/separation-of-duties rules cannot be granted by ordinary roles or responsibilities.

## 2. Existing authorization building blocks

The baseline already contains:
- `AuthorizationService::allows()` for account-level checks.
- `AuthorizationService::allowsForContext()` for contextual checks.
- `EnsurePermission` middleware, which reads only the server-side request attribute `authorization_context` (it does not construct that context from request input).
- `ResponsibilityPolicyEvaluator`, supporting `all`, `assigned`, and `allowlist` scopes, expiration, maximum amount/quantity/discount, and allowed statuses.
- `EloquentPermissionAssignmentRepository`, which loads active membership, role decisions, responsibility assignments, user overrides, Owner, and Super Admin state.
- `GroupCode`, `SiteTypeGroupPolicy`, and the responsibility template catalogue.

**Known gap:** the presence of `allowsForContext()` and middleware does not prove that every resource-specific controller/handler loads its persisted resource and populates `authorization_context`. Contextual enforcement is incomplete until each operation is traced and tested end-to-end.

## 3. Canonical permission domains

Permission keys must remain stable and be registered in `identity_permissions`. The current built-in key catalogue includes these domains and examples:

| Domain | Existing keys / examples | Context that must be server-loaded when relevant |
|---|---|---|
| Product/catalog | `catalog.product.view`, `catalog.product.create`, `catalog.product.content.update`, `catalog.product.seo.update`, `catalog.product.price.view`, `catalog.product.price.update`, `catalog.product.review` | Product/account ownership, current price, product state, assigned category/unit |
| Content | `content.review`, `content.publish`, `content.pages.ownership.transfer` | Persisted content ID, current status, author/editor assignment, publication state |
| Orders/discount | `orders.view`, `orders.create`, `orders.update`, `orders.discount.apply`, `orders.own.view` | Persisted order owner/account, current total, discount policy, current status |
| Refunds/finance | `orders.refund.request`, `orders.refund.approve`, `finance.payments.view`, `finance.invoices.view` | Persisted payment/invoice/refund amount and state; requester/approver separation |
| Inventory/procurement | `inventory.stock.view`, `inventory.stock.record`, `inventory.stock.adjust`, `procurement.suppliers.view`, `procurement.purchase_orders.manage` | Persisted stock item, warehouse/unit, quantity, movement history, purchase-order state |
| Logistics/support | `logistics.shipment.prepare`, `logistics.shipment.dispatch`, `customer.support.view`, `customer.support.reply` | Persisted shipment/order/customer relationship and lifecycle state; only necessary financial fields |
| Site/pages/media | `site.pages.view`, `site.pages.update`, `media.manage` | Persisted page/media ownership and publication state |
| Site settings | `settings.site.view`, `settings.site.update` | Current account and stored setting; site-type changes remain a protected, separate capability |
| Identity | `identity.members.view`, `identity.members.invite`, `identity.members.delete`, `identity.responsibilities.view/manage/assign/approve` | Active membership, target member, assigner's authority scope, assignment status, approver identity |
| Reporting/audit | `analytics.view`, `reports.view`, `audit.view` | Account scope, report row-level scope, and viewer-specific redaction |
| Learning | `learning.course.view`, `learning.enrollment.own.view`, `learning.class.own.view`, `learning.class.assigned.view`, `learning.class.view/manage`, `learning.enrollment.manage`, `learning.attendance.view/manage`, `learning.assignment.manage` | Persisted student/teacher/class assignment, enrollment, class schedule, attendance ownership and status |
| Integrations | `integrations.view`, `integrations.manage` | Integration record/account, allowed operation, secret-handling policy |

This table describes registered keys and the required context contract. It does not assert that a matching business handler already exists for every key.

## 4. Built-in responsibility templates and initial permission profile

The template catalogue is the source for each template's actual default permission list. Group code is a primary workspace mapping, not an independent grant. Where multiple templates share a group, the active responsibility assignment determines the task-specific grants.

| Group code | Template(s) / authority | Exact template permissions or current status |
|---:|---|---|
| 1000 | Owner | Protected authority; sourced only from accounts.owner_user_id. |
| 1010 | Super Admin | Protected authority; requires Owner-approved active identity_super_admins assignment. |
| 1020 | Sales | sales → `orders.view`, `orders.create`, `orders.discount.apply` |
| 1030 | Finance; Refund Reviewer | finance → `orders.view`, `finance.payments.view`, `finance.invoices.view`, `reports.view`<br>refund-reviewer → `orders.view`, `orders.refund.approve` |
| 1040 | Inventory Operator; Warehouse Manager | inventory-operator → `inventory.stock.view`, `inventory.stock.record`<br>warehouse-manager → `inventory.stock.view`, `inventory.stock.record`, `inventory.stock.adjust`, `procurement.suppliers.view` |
| 1050 | Logistics Coordinator | logistics-coordinator → `orders.view`, `logistics.shipment.prepare`, `logistics.shipment.dispatch` |
| 1060 | Content Writer | content-writer → `catalog.product.view`, `catalog.product.content.update` |
| 1070 | Senior Writer / Content Manager; Content Publisher | senior-content-writer → `catalog.product.view`, `catalog.product.content.update`, `content.review`, `content.publish`<br>content-publisher → `catalog.product.view`, `content.publish` |
| 1080 | SEO Specialist | seo-specialist → `catalog.product.view`, `catalog.product.seo.update` |
| 1090 | Senior Manager | senior-manager → `identity.members.view`, `orders.view`, `inventory.stock.view`, `logistics.shipment.prepare`, `reports.view` |
| 1100 | Executive Manager | executive-manager → `settings.site.view`, `analytics.view`, `reports.view`, `identity.members.view`, `identity.responsibilities.view` |
| 1110 | Product and Catalog Manager | product-catalog-manager → `catalog.product.view`, `catalog.product.create`, `catalog.product.content.update`, `catalog.product.price.view`, `catalog.product.price.update` |
| 1120 | Data Entry | data-entry → `catalog.product.view`, `catalog.product.content.update` |
| 1130 | Customer Support | customer-support → `customer.support.view`, `customer.support.reply` |
| 1140 | Order Manager | order-manager → `orders.view`, `orders.update`, `orders.refund.request` |
| 1150 | Procurement | procurement → `procurement.suppliers.view`, `procurement.purchase_orders.manage`, `inventory.stock.view` |
| 1160 | Marketing | marketing → `marketing.campaigns.view`, `marketing.campaigns.manage`, `catalog.product.view`, `catalog.product.seo.update` |
| 1170 | Site and Page Designer | site-page-designer → `site.pages.view`, `site.pages.update`, `media.manage` |
| 1180 | Developer | developer → `integrations.view`, `integrations.manage` |
| 1190 | Site Manager | site-manager → `settings.site.view`, `settings.site.update`, `identity.members.view`, `identity.responsibilities.view` |
| 1200 | Human Resources | human-resources → `identity.members.view`, `identity.members.invite` |
| 1210 | Quality Control | quality-control → `catalog.product.view`, `catalog.product.review`, `orders.view` |
| 1220 | Analyst and Reporting | analyst-reporting → `analytics.view`, `reports.view` |
| 1230 | Auditor | auditor → `audit.view`, `reports.view` |
| 1240 | Integration Manager | integration-manager → `integrations.view`, `integrations.manage` |
| 1250 | Student | student → `learning.course.view`, `learning.enrollment.own.view`, `learning.class.own.view` |
| 1260 | Teacher | teacher → `learning.course.view`, `learning.class.assigned.view`, `learning.attendance.manage`, `learning.assignment.manage` |
| 1270 | Subscriber | subscriber → `account.profile.view`, `orders.own.view` |
| 1280 | Guest Member | guest → `catalog.product.view` |
| 1290 | Class Scheduling and Management | class-manager → `learning.course.view`, `learning.class.view`, `learning.class.manage`, `learning.enrollment.manage`, `learning.attendance.view`, `learning.attendance.manage` |
| 1300 | General Site Member | `general-site-member` → `account.profile.view`, `orders.own.view` (own records only; order capability and resource ownership must be enforced by handlers) |

This matrix was extracted from the current `ResponsibilityTemplates::definitions()` source. It describes template grants, not unconditional grants attached to group codes. Group 1300 now has an explicit minimal built-in template; its own-record permissions are not safe until each relevant handler enforces persisted ownership and site capability. The permission registry must be reconciled with all listed keys in automated tests.

## 5. API handler inventory observed at baseline

The current `backend/routes/api.php` includes these controller groups. The route middleware is only the first check; the controller/service still must enforce ownership, scope, constraints, and approvals using persisted records.

| Route family | Controllers | Context and negative tests required |
|---|---|---|
| Authentication/account/user | `AuthenticationController`, `AccountController`, `UserController` | Inactive/cross-account membership; changing another user's group; client-supplied account or group privilege |
| Responsibilities | `ResponsibilityController` | Unauthorized create/assign/revoke; self-approval; cross-account target; unregistered permission; pending assignment used before approval |
| Super Admin / Owner-only permissions | `SuperAdminController`, `OwnerPermissionController` | Non-owner grant/revoke; forged group code; attempts to change Owner; audit and notification invariants |
| Business profile | `BusinessProfileController` | Read/update without permission; profile/account identity cannot be changed by request spoofing |
| Site settings and identity | `SiteSettingsController`, `SiteIdentityController`, `SiteDomainController`, `SiteSeoController`, `SiteSitemapController`, `SiteUrlSettingsController`, `SiteRegionController` | Read/write permission separation; validated fields; Owner-only type change and downgrade; no cross-account writes |
| Site type migration | `SiteTypeMigrationController` and `ReconcileSiteTypeDowngrade` | Only authorized retry; all affected memberships reconciled; failed/in-progress migration blocks unsafe retries; preserve ownership and access invariants |

The current API does not expose a full set of order/product/inventory/shipment business endpoints yet. Do not report these as implemented handlers simply because their permission keys exist.

## 5.1 Route-by-route authorization matrix

This matrix enumerates every route currently registered in `backend/routes/api.php`. “Covered” means a matching test exists in the repository; it does not mean the entire Gate 1 has passed. “Gap” identifies remaining evidence or an explicit review item.

| Method and path | Handler | Enforcement path | Test evidence / remaining gap |
|---|---|---|---|
| POST `/api/v1/auth/login` | `AuthenticationController::login` | `guest` middleware; validated credentials; Laravel authentication; session regeneration | `AuthenticationSecurityTest` covers invalid credentials and a valid login session; explicit session-fixation regression is not separately asserted |
| POST `/api/v1/auth/logout` | `AuthenticationController::logout` | `auth` middleware; invalidates session and regenerates CSRF token | `AuthenticationSecurityTest` verifies logout clears the authenticated session |
| GET `/api/v1/user` | `UserController::show` | `auth`; returns only the authenticated actor's user/workspace | `UserWorkspaceApiTest`; migration-lock behavior also tested |
| PATCH `/api/v1/user` | `UserController::update` | `auth`; validated name only; application service receives the authenticated actor, not a client-selected user ID | `UserProfileSecurityTest` proves forged group, owner, tenant and wildcard fields are ignored |
| GET `/api/v1/content/pages/{pageId}/ownership-history` | `ContentPageController::ownershipHistory` → `GetContentPageOwnershipHistory` | `auth` + `content.pages.view`; page is tenant-scoped; returns ownership snapshots with previous/new owner and actor names, usernames, reason and timestamp | `ContentPageOwnershipTransferTest` and `MemberDeletionTest` verify manual/deletion transfer history and retained former-owner identity; full CI verification pending |
| POST `/api/v1/content/pages/{pageId}/ownership` | `ContentPageController::transferOwnership` → `TransferContentPageOwnership` | `auth` + `content.pages.ownership.transfer`; tenant-scoped page; target must resolve to an active member of the same account; original author remains unchanged and ownership history is appended | `ContentPageOwnershipTransferTest` covers owner transfer, no-op rejection, permission denial and cross-account target denial; full CI verification pending |
| DELETE `/api/v1/identity/users/{userId}` | `UserManagementController::deleteMember` → `DeleteMember` | `auth` + `identity.members.delete`; server-derived account scope; Owner and active Super Admin protected; soft deletion revokes membership, sessions and tokens; Content application contract transfers supported page ownership while preserving original author | `MemberDeletionTest` covers retained identity, page authorship/ownership history, session revocation, Owner/Super Admin protection, cross-account denial and login rejection; full CI verification pending |
| PATCH `/api/v1/identity/users/{userId}/group` | `UserController::changeGroup` | `auth`; enum validation; `ChangeUserGroup` checks actor authority, target membership and site-type group policy | `ChangeUserGroupTest`; `SuperAdminAuthorityTest` including cross-account list isolation |
| GET `/api/v1/account` | `AccountController::show` | `auth`; `CurrentAccount` resolves server-side membership; fails if no unique account context | `SingleAccountIdentityInvariantTest` |
| GET `/api/v1/settings/site-type-migration` | `SiteTypeMigrationController::show` | `auth`; current account resolved from actor; immutable account Owner check; tenant-scoped migration query | Owner path in `SiteTypeDowngradeMigrationTest`; non-owner denial in `SiteTypeMigrationAuthorizationTest` |
| POST `/api/v1/settings/site-type-migration/retry` | `SiteTypeMigrationController::retry` | `auth`; current account and Owner check; only a failed migration for that tenant may be selected | Non-owner denial and checkpoint retry/idempotency in `SiteTypeMigrationAuthorizationTest`; atomic retry is guarded by a transaction/row lock and conditional status update; checkpoint recovery is tested |
| GET `/api/v1/identity/responsibilities` | `ResponsibilityController::index` | `auth` + `identity.responsibilities.view`; server-resolved tenant | `SensitiveRouteAuthorizationTest` verifies the unauthorised member receives 403; `ResponsibilityManagementTest` covers successful owner operations |
| POST `/api/v1/identity/responsibilities` | `ResponsibilityController::store` | `auth` + `identity.responsibilities.manage`; input validation and application service | `ResponsibilityManagementTest`; `SensitiveRouteAuthorizationTest` denies ungranted writes |
| GET `/api/v1/identity/responsibility-templates` | `ResponsibilityController::templates` | `auth` + `identity.responsibilities.view`; canonical template catalogue | `BuiltInResponsibilityTemplateCatalogTest`; `ResponsibilityManagementTest`; `SensitiveRouteAuthorizationTest` denies ungranted reads |
| POST `/api/v1/identity/responsibility-templates/{templateCode}` | `ResponsibilityController::storeTemplate` | `auth` + `identity.responsibilities.manage`; template code and scope/constraint validation | `ResponsibilityManagementTest`; registry test |
| GET `/api/v1/identity/responsibility-audit-events` | `ResponsibilityController::audit` | `auth` + `identity.responsibilities.view`; tenant-scoped audit query | `ResponsibilityManagementTest`; audit reads are tenant-scoped by the server-resolved account; route-level denial is covered by `SensitiveRouteAuthorizationTest` |
| POST `/api/v1/identity/users/{userId}/responsibilities` | `ResponsibilityController::assign` | `auth` + `identity.responsibilities.assign`; actor/target account membership and assignment policy in application service | `ResponsibilityManagementTest`; `ResponsibilityApprovalSecurityTest` |
| POST `/api/v1/identity/responsibility-assignments/{assignmentId}/approve` | `ResponsibilityController::approve` | `auth` + `identity.responsibilities.approve`; tenant-scoped assignment; pending state, active subject membership and separation of duties | `ResponsibilityApprovalSecurityTest` |
| POST `/api/v1/identity/responsibility-assignments/{assignmentId}/reject` | `ResponsibilityController::reject` | Same scoped approval authority; only pending assignments; requester cannot reject their own assignment | `ResponsibilityApprovalSecurityTest` |
| DELETE `/api/v1/identity/responsibility-assignments/{assignmentId}` | `ResponsibilityController::revoke` | `auth` + `identity.responsibilities.assign`; tenant-scoped assignment and audit event | `ResponsibilityApprovalSecurityTest` |
| GET `/api/v1/identity/super-admins` | `SuperAdminController::index` | `auth` + `identity.responsibilities.view`; current-account tenant scope and active authority rows | `SuperAdminAuthorityTest::test_super_admin_listing_is_scoped_to_the_authenticated_account` verifies cross-account isolation |
| POST `/api/v1/identity/super-admins/{userId}` | `SuperAdminController::store` | `auth`; actual Owner check from `accounts.owner_user_id`; active target membership; transactional assignment and audit | `SuperAdminAuthorityTest` |
| DELETE `/api/v1/identity/super-admins/{userId}` | `SuperAdminController::destroy` | `auth`; actual Owner check; tenant-scoped active assignment; transactional revoke and audit | `SuperAdminAuthorityTest` |
| GET `/api/v1/identity/permissions/owner-only/{userId}` | `OwnerPermissionController::show` | `auth`; current account and active target membership; tenant-scoped permission lookup | `OwnerOnlyAuthorizationTest` verifies delegation state is visible only to the Owner or target member |
| PUT `/api/v1/identity/permissions/owner-only/{userId}` | `OwnerPermissionController::update` | `auth`; actual Owner only; active target membership; Owner cannot receive delegated grant; transactional override | `OwnerOnlyAuthorizationTest` |
| GET `/api/v1/business/profile` | `BusinessProfileController::show` | `auth` + `business.profile.view`; tenant-scoped profile; Commerce capability boundary | `BusinessProfileApiTest` |
| PATCH `/api/v1/business/profile` | `BusinessProfileController::update` | `auth` + `business.profile.update`; validated fields, tenant scope and Commerce capability | `BusinessProfileApiTest` |
| GET `/api/v1/settings/site` | `SiteSettingsController::show` | `auth` + `settings.site.view`; `CurrentAccount`; tenant-scoped repositories | `ProtectedSiteSettingsAuthorizationTest`; `SiteTypeDowngradeMigrationTest` |
| PATCH `/api/v1/settings/site` | `SiteSettingsController::update` | `auth` + `settings.site.update`; site-type change separately permission-checked; destructive downgrade requires Owner confirmation and migration lock | `ProtectedSiteSettingsAuthorizationTest`; `SiteTypeDowngradeMigrationTest` and `SiteTypeMigrationMatrixTest` cover all 30 transitions; see Gate 2 evidence |
| GET/PATCH `/api/v1/settings/site/identity` | `SiteIdentityController::show/update` | View/update permissions separated; tenant-scoped identity repository | `ProtectedSiteSettingsAuthorizationTest`; field-level positive cases should remain in regression suite |
| GET/PATCH `/api/v1/settings/site/domain` | `SiteDomainController::show/update` | View/update permissions separated; tenant-scoped domain repository | `ProtectedSiteSettingsAuthorizationTest`; domain validation/isolation tests |
| GET/PATCH `/api/v1/settings/site/seo` | `SiteSeoController::show/update` | View/update permissions separated; tenant-scoped SEO repository | `ProtectedSiteSettingsAuthorizationTest`; SEO tests |
| GET/PATCH `/api/v1/settings/site/sitemap` | `SiteSitemapController::show/update` | View/update permissions separated; tenant-scoped sitemap repository | `ProtectedSiteSettingsAuthorizationTest`; sitemap tests |
| GET/PATCH `/api/v1/settings/site/urls` | `SiteUrlSettingsController::show/update` | View/update permissions separated; tenant-scoped URL settings repository | `ProtectedSiteSettingsAuthorizationTest`; URL foundation tests |
| GET `/api/v1/regions` | `SiteRegionController::index` | Intentionally public read-only reference data; no tenant mutation | `SettingsSiteRegionsApiTest` |

The route matrix and tests now cover the registered backend surface: authentication/session lifecycle, forged user-profile fields, denied permission-protected routes, owner-only authority, tenant-scoped Super Admin listing, responsibility lifecycle, and migration status/retry. The remaining limitation is product scope, not an unreviewed existing handler: permission keys for product, orders, finance, inventory, logistics, content, learning and integrations remain definitions only wherever no matching business handler exists, and are not counted as delivered operations.

## 6. Required trusted-context contract

A handler may call `allowsForContext($tenantId, $actorId, $permission, $context)` only after it has:
1. Resolved the current account from the authenticated actor on the server.
2. Loaded the target resource using account-scoped queries (not by trusting a client-supplied owner/account).
3. Derived context values from persisted resource records and validated operation inputs.
4. Verified the resource belongs to the current account and its lifecycle permits the operation.
5. Passed only the minimal fields needed by the policy, e.g. `assigned_user_id`, `amount`, `discount_percent`, `quantity`, `status`, `category_id`.
6. Denied access if a required resource/context value is missing, malformed, stale, or ambiguous.
7. Applied any additional workflow approval/separation-of-duties rules before mutation.

Do not add a global middleware that guesses a resource from arbitrary route parameters. Context must be assembled by a resource-specific controller/application handler after the record is loaded.

## 7. Negative-test acceptance matrix

Every resource-specific operation must have tests for:
- Anonymous actor (401) and inactive/missing account membership (403).
- Actor from account A requests a resource from account B (denied, no mutation).
- Client spoofs `tenant_id`, `owner_user_id`, `assigned_user_id`, `amount`, `discount_percent`, or `status`; persisted values must drive the decision.
- Missing or invalid required context fails closed.
- Scope mismatch (unassigned user/class/order/category/unit) is denied.
- Numeric limit boundary: exactly at limit allowed when policy says inclusive; one unit above denied.
- Expired responsibility and pending/revoked assignment are denied.
- Explicit DENY beats role/responsibility ALLOW, except the immutable Owner invariant as currently specified.
- Requester cannot approve their own sensitive assignment/refund where separation of duties applies.
- Successful and denied sensitive operations are audited without leaking secrets or unrelated customer data.

## 8. Implementation status

- [x] Existing authorization service, permission reducer, responsibility policy evaluator and protected Owner/Super Admin rules identified.
- [x] Initial permission-domain and handler inventory documented from the current repository.
- [x] Add a registry-existence guard before all Owner/Super Admin/wildcard-role decisions and unit tests for unknown and malformed keys; latest CI passed.
- [x] Add a feature test proving every permission-protected route references a registered `identity_permissions` key.
- [x] Snapshot and test the exact group-code and permission/effect mapping for all 32 built-in responsibility templates.
- [x] Trace every registered route/controller/service and classify account-level vs resource-context authorization in the route-by-route matrix.
- [x] Wire server-derived account/member context into the existing responsibility-assignment and business-profile handlers; no product/order resource handlers are currently registered.
- [x] Add negative tests for every permission-protected route plus operation-specific Owner, Super Admin, membership, cross-account, approval, migration, and forged-input cases.
- [x] Run Pint, PHPStan, full unit/feature suite and architecture-boundary checks on the final candidate commit; resolve every failure/risky test before declaring complete (CI run `37961935386`: success).


## 6. User-management routes added on 2026-10-11 — pending security sign-off

The current implementation adds the following route families: permission catalogue; role list/create/update; group list/create and member assign/remove; invitation list/create/revoke; activity log read; user-policy settings read/update. These routes are **not covered by the earlier Gate 1 completion statement** until the latest code has passed CI and the following are verified:

- owner/member allowed and denied cases for every new permission-protected endpoint;
- cross-account tests for role/group/invitation/activity/settings reads and writes;
- system/Owner-class roles cannot be edited or assigned through generic groups, and owner-only capabilities cannot be granted through generic role editing;
- invitation expiry/revocation/token-hash behavior and absence of token disclosure in logs;
- settings that are only persisted are not represented as enforced until their lifecycle handlers consume them;
- all new controller operations conform to the Identity application-service boundary and the API route-status/permission matrix stays synchronized.

The current invitation API supports token creation, manual one-time token copying, listing, and revocation. Automated email delivery and public acceptance/account activation are not implemented yet. Do not treat this addition as release-ready until the outstanding tests, architectural review, and green CI are complete.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
