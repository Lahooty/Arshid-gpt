# Authorization Operation Context Audit

**Status:** Initial implementation inventory; not a claim that every business handler is secured.
**Branch:** `feat/authorization-operation-context-audit`
**Baseline:** `2ef26c16516c98ffb13e375d5b973032bf8dc0dc`

## 1. Non-negotiable rules

1. Account ownership comes only from persisted `accounts.owner_user_id`; group codes and user input cannot establish ownership.
2. Super Admin is a separately persisted, Owner-approved authority assignment. Group code `1010` alone is not authority.
3. Group codes select workspaces/classifications; they do not grant permissions by themselves.
4. The account's active membership, permission assignments, role/group relations, responsibility assignments, and resource data must be read from the server-side source of truth.
5. A request parameter, hidden field, header, or client JSON value must never establish resource ownership, assignment, amount, discount, status, tenant/account, or authorization scope.
6. Unknown permission keys, malformed policies, missing required context, inactive memberships, and cross-account resources fail closed.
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
| Content | `content.review`, `content.publish` | Persisted content ID, current status, author/editor assignment, publication state |
| Orders/discount | `orders.view`, `orders.create`, `orders.update`, `orders.discount.apply`, `orders.own.view` | Persisted order owner/account, current total, discount policy, current status |
| Refunds/finance | `orders.refund.request`, `orders.refund.approve`, `finance.payments.view`, `finance.invoices.view` | Persisted payment/invoice/refund amount and state; requester/approver separation |
| Inventory/procurement | `inventory.stock.view`, `inventory.stock.record`, `inventory.stock.adjust`, `procurement.suppliers.view`, `procurement.purchase_orders.manage` | Persisted stock item, warehouse/unit, quantity, movement history, purchase-order state |
| Logistics/support | `logistics.shipment.prepare`, `logistics.shipment.dispatch`, `customer.support.view`, `customer.support.reply` | Persisted shipment/order/customer relationship and lifecycle state; only necessary financial fields |
| Site/pages/media | `site.pages.view`, `site.pages.update`, `media.manage` | Persisted page/media ownership and publication state |
| Site settings | `settings.site.view`, `settings.site.update` | Current account and stored setting; site-type changes remain a protected, separate capability |
| Identity | `identity.members.view`, `identity.members.invite`, `identity.responsibilities.view/manage/assign/approve` | Active membership, target member, assigner's authority scope, assignment status, approver identity |
| Reporting/audit | `analytics.view`, `reports.view`, `audit.view` | Account scope, report row-level scope, and viewer-specific redaction |
| Learning | `learning.course.view`, `learning.enrollment.own.view`, `learning.class.own.view`, `learning.class.assigned.view`, `learning.class.view/manage`, `learning.enrollment.manage`, `learning.attendance.view/manage`, `learning.assignment.manage` | Persisted student/teacher/class assignment, enrollment, class schedule, attendance ownership and status |
| Integrations | `integrations.view`, `integrations.manage` | Integration record/account, allowed operation, secret-handling policy |

This table describes registered keys and the required context contract. It does not assert that a matching business handler already exists for every key.

## 4. Built-in responsibility templates and initial permission profile

The template catalogue is the source for each template's actual default permission list. Group code is a primary workspace mapping, not an independent grant. Where multiple templates share a group, the active responsibility assignment determines the task-specific grants.

| Group | Template(s) | Initial permission profile |
|---|---|---|
| 1000 | Owner | Protected owner authority from `accounts.owner_user_id`; not an assignable template |
| 1010 | Super Admin | Protected site-wide authority from approved `identity_super_admins` record; never Owner-only authority |
| 1020 | Sales | Orders view/create and bounded discount application |
| 1030 | Finance; Refund Reviewer | Financial/payment/invoice/report viewing; refund approval is separate from request |
| 1040 | Inventory Operator; Warehouse Manager | Stock viewing/recording; stock adjustment and supplier visibility only for the warehouse-manager template |
| 1050 | Logistics Coordinator | Order view and shipment prepare/dispatch; financial visibility must be state-limited |
| 1060 | Content Writer | Product view and content update; no implicit publish permission |
| 1070 | Senior Writer / Content Manager; Content Publisher | Review/publish rights according to the selected template; publisher does not get all content-management rights |
| 1080 | SEO Specialist | Product view and SEO metadata update |
| 1090 | Senior Manager | Operational coordination/reporting grants from its template; not unrestricted administration |
| 1100 | Executive Manager | Site settings view, analytics/reporting and member/responsibility view; not Owner-only control |
| 1110 | Product and Catalog Manager | Product create/content update and price view/update |
| 1120 | Data Entry | Product view/content update |
| 1130 | Customer Support | Support view/reply |
| 1140 | Order Manager | Order view/update and refund request; approval remains separate |
| 1150 | Procurement | Supplier view, purchase-order management, stock view |
| 1160 | Marketing | Campaign view/manage and product view/SEO update |
| 1170 | Site and Page Designer | Page view/update and media management |
| 1180 | Developer | Explicit integration view/manage only; no implicit code execution or admin authority |
| 1190 | Site Manager | Ordinary site settings and member/responsibility view; protected changes remain separately gated |
| 1200 | Human Resources | HR-specific template permissions only; lifecycle decisions still require policy and audit |
| 1210 | Quality Control | QC-specific template permissions only |
| 1220 | Analyst and Reporting | Reporting/analytics permissions only |
| 1230 | Auditor | Audit/report access according to the template; no implicit mutation permission |
| 1240 | Integration Manager | Integration-specific permissions only |
| 1250 | Student | Own enrollment/class and course viewing, subject to resource ownership |
| 1260 | Teacher | Assigned/authorized class and learning-management permissions; not all classes by default |
| 1270 | Subscriber | Own-scope subscription/customer permissions only |
| 1280 | Guest Member | Minimal guest permissions; no cross-member data |
| 1290 | Class Scheduling and Management | Class management/scheduling permissions within assigned and authorized class scope |
| 1300 | General Site Member | General member baseline only; no implicit administrative or cross-member access |

For the final exact matrix, extract each template's complete `permissions` array directly from `ResponsibilityTemplates::definitions()` and reconcile it with the database catalogue and `GroupCode`/site-type catalogue. Do not silently infer grants from group names.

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
- [ ] Generate and test a machine-checked exact permission-to-template catalogue.
- [ ] Trace every route/controller/service and classify account-level vs resource-context authorization.
- [ ] Wire resource-specific trusted context into each existing operation that needs it.
- [ ] Add end-to-end negative tests for each protected operation.
- [ ] Run Pint, PHPStan, full unit/feature suite and CI; resolve every failure/risky test before declaring complete.
