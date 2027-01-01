# Stage 5 — API and Controller Completion Audit

**Branch:** `stage-5-api-controller-final`  
**Baseline:** `ffa8d93d0871eccc19282f65cb8ff4bfda879db0` (`backend`, after domain-secret, campaign-transaction, admin-media and media-version hardening)  
**Purpose:** complete the implemented API surface and improve controller boundaries without weakening data integrity, authorization, audit history, or compatibility.

## 1. Non-negotiable acceptance rules

1. No destructive data cleanup, history deletion, silent data rewriting, or schema change as part of a controller-only refactor.
2. Preserve every existing route's method, URI, route name, middleware, status code, response envelope, validation semantics, and side effects unless a separately reviewed API change explicitly approves otherwise.
3. Every protected operation must authorize on the server. Client-supplied IDs, group codes, roles, status, ownership, account scope, amounts, and permission claims are never authority.
4. Resource-level operations must load the persisted resource and derive authorization context from it before mutation.
5. State changes that write domain state and publish events must preserve the same transaction/outbox boundary.
6. Preserve idempotency, optimistic/pessimistic concurrency guards, version history, audit events, media usage references, and immutable Owner invariants.
7. Controller extraction is behavior-preserving first. Shared code is consolidated only when semantics are identical; similar-looking operations with different bounded-context ownership or authorization rules remain separate.
8. No critical test is deleted, skipped, or weakened. Every extraction must add/retain route, authorization, validation, response-contract, and no-mutation-on-denial coverage.
9. Do not claim unimplemented business APIs exist because permission keys or frontend placeholders exist.
10. No production deployment or production database action.

## 2. Baseline inventory

Static inventory of the selected backend branch:

- 30 HTTP controller classes (including the base controller).
- `backend/routes/api.php` is approximately 29.5 KB.
- 88 feature-test files are present under `backend/tests/Feature`.
- `MediaLibraryController.php` is the clear outlier: approximately 185 KB / 4,374 lines / 50 methods.
- `UserManagementController.php`: approximately 36.7 KB / 674 lines / 19 methods.
- `UserController.php`: approximately 24.2 KB / 541 lines / 10 methods.
- Media image and video operations already have separate controllers, which should remain separate because their media-processing contracts and safety constraints differ.

This is a source inventory, not a runtime route count or security certification. The exact route list and middleware must be generated/verified by Laravel on CI after each route change.

## 3. Controller boundary decisions

### Keep separate

- `MediaImageOperationsController` and `MediaVideoOperationsController`: separate media types and processing pipelines.
- `SiteIdentityController`, `SiteDomainController`, `SiteSeoController`, `SiteSitemapController`, `SiteUrlSettingsController`, and `SiteTypeMigrationController`: distinct data ownership, lifecycle and/or privileged operations. Do not merge merely because they share the `/settings/site` prefix.
- `ProcessingPolicyController` and `ManualReplicationController`: policy configuration is not the same capability as dispatch/retry of integration deliveries.
- `ContentPageController` and `ContentCommentController`: separate aggregates and lifecycle rules.
- `SuperAdminController` and `OwnerPermissionController`: distinct protected authority operations; preserve the persisted Owner source of truth.
- `UserController` and `UserManagementController`: currently split between self/directory operations and privileged member/role/group management. Reassess method-level cohesion before moving methods, but do not merge them into a larger identity controller.

### Refactor first

1. **Asset / MediaLibraryController** — first extraction candidate. It combines library browsing/upload, versions, admin user-library inspection, transfers, bulk operations, usage/alt text, folders, and settings in one 4,374-line controller. Split by independently testable API responsibility while preserving Site/User library isolation and all audit/version/usage behavior. Keep a small route-facing controller per responsibility and move shared mechanics to explicit collaborators, not copied helper methods.
2. **Identity / UserManagementController** — inspect cohesive groups (member lifecycle, roles/groups, settings/activity, avatar management). Extract only after tracing shared authorization and transaction behavior.
3. **Identity / UserController** — keep self-profile/password, member directory/profile, avatar streaming, and group-change authorization boundaries distinct; consider focused controllers only where they reduce coupling.
4. **Route registry** — audit every route for a matching handler, explicit permission middleware or a documented service-level Owner invariant, throttling where abuse-sensitive, parameter constraints, stable route names, and adversarial tests.

## 4. Known API completeness boundary

The current route registry includes implemented areas such as Identity, Content, Asset, Settings, Business Profile, Automation campaign definitions, and Integration policy/replication operations.

The permission catalogue is not proof of implementation. The current project documentation explicitly states that complete business handlers for Commerce/orders, Product/catalog, Inventory/stock, Logistics/shipments, Payment, CRM, Learning, and other bounded contexts are not all implemented. Those APIs must be delivered as vertical slices with:
- an owning bounded context and application contract;
- request/response DTOs and validation;
- registered permission keys and server-side authorization;
- resource-level scope checks;
- transaction and idempotency rules where state changes require them;
- audit/outbox behavior where applicable;
- positive, negative, concurrency, and data-preservation tests;
- documented API contracts.

Do not create generic placeholder CRUD endpoints for these domains.

## 5. Execution sequence

### Slice 0 — inventory and baseline
- [x] Record current controller inventory and sizes.
- [x] Record keep-separate decisions based on ownership/lifecycle boundaries.
- [ ] Generate current Laravel route list and compare it to route declarations.
- [ ] Capture baseline CI and focused test results on this branch.

### Slice 1 — Asset MediaLibrary controller decomposition
- [x] Inventory all 31 public MediaLibraryController methods and confirm each has a route declaration; identify the three admin user-media read routes as the first extraction group.
- [x] Identify the shared support surface; move the 27 shared private helpers to an abstract support base and expose them as protected without changing their bodies.
- [x] Extract the three admin user-media read handlers to MediaAdminController; preserve their method bodies and existing route names, paths, constraints, and middleware.
- [x] Run Pint, PHPStan, unit/feature tests, media conversion integration tests, and architecture boundary tests in CI run [#2924](https://github.com/Lahooty/Arshid-gpt/actions/runs/53204812185) — all successful on the PR head commit.
- [x] Extract media-version endpoints into `MediaVersionController` and admin user-media reads into `MediaAdminController`.
- [x] Extract folder endpoints into `MediaFolderController` and library settings endpoints into `MediaLibrarySettingsController`; preserve route names, paths, constraints and permission middleware.
- [x] Extract single and bulk media transfer endpoints into `MediaTransferController`; preserve source/destination authorization, ownership lineage, audit reporting and route middleware.
- [x] Extract bulk delete/restore/move/purge endpoints into `MediaBulkOperationsController` and usage/alt-text endpoints into `MediaUsageController`; retain per-library checks, transactions, after-commit purge dispatch and audit behavior.
- [ ] Continue extracting the remaining independent media API responsibilities into focused controllers.
- [x] Existing media security, library isolation, versioning, transfer, malware-scan, and purge recovery suites passed in the full CI run; review new focused tests after each subsequent extraction.

### Slice 1b — API data safety and transaction integrity
- [x] Keep domain verification tokens out of settings API responses; expose only a boolean indicating whether a token is configured.
- [x] Prevent generic site-settings updates from replacing the server-managed verification token.
- [x] Add feature regression tests for secret redaction and attempted client-side token replacement.
- [x] Make automation campaign create/update/activate/pause/archive operations atomic with their audit records; lock rows during updates and state transitions.
- [x] Add a failure-injection feature test proving campaign creation rolls back when audit persistence fails.
- [ ] Verify the campaign audit-failure regression test in the full CI run on the current PR head. The domain-secret and campaign transaction code are already present in the rebased `backend` base commit.

### Slice 2 — Identity controller cohesion and authorization
- [ ] Trace every Identity route to its handler and application service.
- [ ] Reconcile route middleware with the central permission registry and Owner/Super Admin invariants.
- [ ] Test unauthenticated, inactive, denied, forged input, unauthorized resource and no-mutation cases.
- [ ] Extract cohesive handler groups only where the result reduces coupling.

### Slice 3 — API gap closure by vertical slice
- [ ] Prioritize missing API capabilities from the canonical roadmap and actual product scope.
- [ ] Implement one bounded context slice at a time; do not scaffold all 22 contexts.
- [ ] Add permissions, migrations (if needed), contracts, handlers, tests and docs together.
- [ ] Keep public contracts backward-compatible unless explicitly approved.

### Slice 4 — final acceptance
- [ ] Route inventory reconciled with actual Laravel route output.
- [ ] All changed endpoints have route/contract and authorization tests.
- [ ] No route-name or response-shape regressions.
- [ ] Pint, PHPStan, unit, feature, integration, architecture and relevant CI jobs pass on the exact final commit.
- [ ] Report staging/UAT limitations separately from CI evidence.

## 6. Explicit stop conditions

Stop the extraction and do not merge it if:
- any route loses or gains middleware unintentionally;
- a denied request mutates data or writes an audit event incorrectly;
- response keys/status codes change without approval;
- any version, usage, moderation, ownership, or delivery history disappears;
- a concurrency guard or idempotency invariant is weakened;
- Site and User media cross-access becomes possible;
- a migration is required but not reviewed for preservation and rollback;
- CI/static analysis fails or required test evidence is unavailable.

**Current status:** Slice 0 inventory is recorded. Slice 1 has progressed: admin user-media reads and media versions are already in the backend base; this PR separates folder, library-settings, transfer, bulk-operation and usage APIs into focused controllers while shared media authorization and library support remain centralized. Domain verification-token protection and atomic campaign/audit writes are also on the current `backend` base. The folder/settings extraction and campaign audit-failure regression test are awaiting full CI. Remaining MediaLibrary responsibilities, Identity controller cohesion, the full route audit, and missing business API vertical slices are still open. Stage 5 is not complete.
