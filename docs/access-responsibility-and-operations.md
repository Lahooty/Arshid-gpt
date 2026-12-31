# Access, Responsibility, Ownership & Operational Control

**Status:** Product/architecture specification; the initial responsibility-definition and combined-assignment backend slice is implemented on `backend`. Remaining items are not implied to be complete.  
**Scope:** Arshida's configurable identity authorization, ownership invariants, auditability, lifecycle, and the operational handoffs between order, inventory, logistics, and finance.  
**Architecture constraint:** Laravel 13 modular monolith; DDD; PostgreSQL database isolated per independent site; Redis; contracts/events between bounded contexts. Existing `tenant_id` columns are local to a site's database pending separately reviewed schema work. This document does not authorize shared cross-site databases, a cross-site administrator, microservices, or cross-context table access.

## 1. Purpose and product boundary

Arshida is an advanced content management and business-operations platform, not a full ERP. Its access model must be simple by default for small businesses and configurable for large or sensitive organizations.

The system must model real responsibilities, permissions, data scopes, approvals, and conditions without forcing users to understand permission tables.

Core principles:
- Separate identity type, responsibility, effective permission, data scope, and lifecycle state.
- Offer built-in responsibility templates, custom responsibilities, and a guided responsibility designer.
- Permit configurable controls while preserving non-negotiable security and ownership invariants.
- Log auditable events and show customer-relevant events in that customer's workspace.
- Preserve historical content attribution and financial records independently from a person's current access.
- Treat AI agents and bots as permission-controlled actors, never as superusers.

## 2. Ownership and authority

### 2.1 Immutable Owner
Each account has exactly one Owner, established by the successful site/account-creation transaction and stored in `accounts.owner_user_id`, as required by `AGENTS.md` and the implementation protocol.

Ownership is not an ordinary role or permission. No role, group, responsibility, level, permission override, workflow, API operation, or AI action may create a second Owner or transfer, remove, or claim the existing ownership. This invariant cannot be relaxed through configurable settings.

The Owner may manage responsibilities, access policies, and configuration within the product's rules. Fundamental changes to the primary site profile require Owner approval.

### 2.2 Super Admin
Membership in the Super Admin group automatically grants the full Super Admin authority set. Super Admin authority does not include taking, removing, or transferring Owner identity.

- Adding a Super Admin group member requires Owner approval.
- Only the Owner may remove or suspend a Super Admin group member.
- A Super Admin may independently approve other fundamental changes, except changes explicitly reserved to the Owner.
- Each fundamental change must be logged and the Owner must be notified.

### 2.3 Fundamental-change approval
- Fundamental changes to the primary site profile: Owner approval only.
- Other fundamental changes: approval by either Owner or Super Admin is sufficient.
- Owner notification is mandatory for fundamental changes, regardless of which authorized person approved them.
- Ordinary low-risk actions (for example, editing text, images, and basic publishing) follow the actor's effective permissions and do not require mandatory Owner/Super Admin approval.

The implementation must define the precise catalogue of fundamental changes before enforcement is considered complete.

## 3. Identity, responsibilities, and effective permissions

These are separate concepts:
1. **Identity kind:** human, AI agent, or bot.
2. **Responsibility:** the work assigned to an actor, such as writer, senior writer, manager, inventory, or logistics.
3. **Effective permissions:** allowed actions, data scope, conditions, time bounds, and required approvals.

An actor may hold multiple responsibilities. Combining responsibilities must not bypass separation-of-duties or approval controls for sensitive operations.

**Implemented slice (backend):** custom responsibility definitions use centrally registered permission keys; members may hold multiple assignments; assignments remain pending until a different active authorized member approves them; only active assignments affect authorization. Responsibility grants combine with role grants only when the operation context satisfies the responsibility's policy; deny precedence is preserved. Owner-only capabilities cannot be granted through a responsibility.

The built-in catalogue now contains 32 operational templates with stable template codes and registered permission keys: Content Writer (1060), Senior Writer / Content Manager (1070), SEO Specialist (1080), Content Publisher, Sales (1020), Finance (1030), Inventory Operator (1040), Warehouse Manager, Logistics Coordinator (1050), Customer Support (1130), Order Manager (1140), Refund Reviewer, Procurement (1150), Marketing (1160), Product and Catalog Manager (1110), Data Entry (1120), Senior Manager (1090), Executive Manager (1100), Site and Page Designer (1170), Developer (1180), Site Manager (1190), Human Resources (1200), Quality Control (1210), Analyst and Reporting (1220), Auditor (1230), Integration Manager (1240), Student (1250), Teacher (1260), Subscriber (1270), Guest Member (1280), Class Scheduling and Management (1290), and General Site Member (1300). Every operational template has a primary group-code mapping. Closely related duties may share a group while their templates retain separate permission sets.

Owner and Super Admin are separate protected system-authority profiles, not ordinary responsibility templates. Owner identity is sourced exclusively from `accounts.owner_user_id` and can only be established during site creation. Super Admin authority is persisted separately in `identity_super_admins`, can be assigned or revoked only by the Owner, has an independent audit trail, and grants site permissions without bypassing Owner-only capabilities. A `group_code` label alone never grants Super Admin authority. The class-management group code is 1290.

Still outstanding: wiring scope/constraint evaluation into every resource-specific business operation and delivering the full React/TypeScript management UI. The existence of a template or registered permission does not claim that every downstream business operation has already been implemented.

The system must support:
- Built-in responsibility templates.
- Responsibilities created from scratch.
- A guided designer with business-language UI.
- Scope by organizational unit and data domain.
- Action-level abilities such as view, create, edit, publish, approve, and manage.
- Copying responsibilities from other users, except Owner and Super Admin.
- Review and approval before a copied responsibility becomes active.
- Revalidation of person-, unit-, and data-specific constraints during copying.

The default experience is simple. Owner or Super Admin may enable more detailed controls for sensitive businesses. Customization must never override immutable Owner rules or mandatory platform security boundaries.

### 3.1 Canonical code catalog

The database-backed `identity_code_catalog` is the canonical inventory of built-in identity codes. Its unique key is the pair `(namespace, code)`, because group codes and responsibility-template identifiers represent different concepts and must not be conflated.

- `namespace=group` stores all numeric group codes, labels, categories, lifecycle status, assignability, descriptions, and metadata.
- `namespace=responsibility_template` stores every built-in responsibility template under its stable slug code and records its required primary group-code mapping in metadata.
- Every template has a stable template code and a primary group-code mapping. Distinct task templates may share a primary group, while keeping their own permission sets.
- The numeric group-code pattern uses four-digit codes. Code `1290` is assigned to Class Scheduling and Management. The group-code sequence is defined in the canonical catalog and must remain synchronized with the `GroupCode` enum. User `SID` format is `username + creation date (Ymd) + group code + event time (Hi) + 12 uppercase hexadecimal random characters`. The random suffix lowers collision probability, while the unique database constraint on `users.sid` enforces uniqueness.
- Owner (`1000`) is protected and non-assignable. Super Admin (`1010`) is assignable only through the Owner-approved authority workflow; a catalog entry or group code alone never grants authority.

The catalog is seeded by migration and tested against the `GroupCode` enum and the built-in template inventory. The enum remains a compile-time convenience for domain code; changes to either representation must be kept in sync and covered by the catalog consistency test.

## 4. Permission table and administration

Arshida defines the initial access-level table and allowed upward/downward transitions. Afterward, Owner and Super Admin can manage responsibilities and access levels to meet the organization's needs.

New responsibilities and levels must be configurable. All changes are subject to authority checks, audit logging, and relevant approval workflows. No table entry or custom level may grant Owner identity.

Managers may create users and propose permissions only within their own authority and responsibility scope. A proposed grant is not active until the required approval is complete. The general approval path may be finalized by Owner or Super Admin; adding a Super Admin is Owner-only.

## 5. Data scope and least privilege

Default access follows need-to-know. For example, logistics may see delivery address and shipment status without automatically seeing unrelated financial details.

The access system must support:
- Responsibility-based data access.
- Explicitly controlled cross-unit exceptions.
- Temporary grants with expiration.
- Scope restrictions by data type, customer, order, or other defined resource.
- Auditing of grants, scope changes, access revocations, and relevant sensitive actions.

An exception may be configured only by an actor with sufficient authority and cannot bypass immutable ownership or other platform security invariants.

## 6. User lifecycle, suspension, and return

There is no permanent-versus-temporary user category. Every user has a lifecycle; collaboration can end after a week or a lifetime.

### 6.1 Suspension
A manager in the reporting chain may suspend a user within the manager's authorized scope and the organization's policy.

While suspended, the user must be unable to perform any operation and should receive only an appropriate message through the error-handling path. The suspension, actor, timestamp, reason when supplied, and subsequent decisions must be audited.

### 6.2 Restoration or final revocation
HR, Super Admin, or Owner may decide whether to restore access or finalize revocation, subject to the configured policy.

Notifications:
- If Super Admin makes the final decision, notify Owner.
- If HR makes the final decision, notify both Owner and the relevant unit manager.
- Record all decisions in the audit log.

### 6.3 End of collaboration and re-entry
Ending collaboration must not erase historical records. The user's active access is revoked or reduced according to the pre-defined lifecycle/access table.

If the person returns, previous permissions are not automatically restored. A valid current level and responsibilities must be applied through the defined transition and approval rules.

## 7. Data ownership versus financial history

These are separate categories and must not be conflated.

### 7.1 Content and operational data
Content, images, and other operational/content data retain their historical attribution but may have their current ownership/responsibility transferred to an authorized Owner or senior user when a user leaves or is removed.

If the last senior user leaves, current ownership/responsibility for these data transfers to the Owner. Removing the creator's account must not orphan or unintentionally delete the data.

### 7.2 Purchases, bank-related records, and issued invoices
Purchase history, necessary banking records, and issued invoices are independent of content ownership:
- Removing or downgrading a user does not delete purchase history or issued invoices.
- A user at the lowest customer access level can see their own purchase history as any other customer can, but not other customers' financial data.
- Content ownership transfer must not delete or unintentionally change financial history.
- Retention and visibility of banking information must follow an explicitly defined policy and applicable legal obligations; this document does not prescribe indefinite retention of every banking datum.

## 8. Fundamental changes, site profile, and rollback

### 8.1 Site profile
All site-profile changes require approval by Owner or Super Admin. Fundamental changes to the primary site profile require Owner approval only. This policy is separate from the ordinary low-risk content-change policy.

### 8.2 Thirty-day rollback
All technical changes that are safely reversible must support rollback for up to 30 days.

Rollback is not a blind undo: check dependencies, related data, downstream effects, and external-system state before applying it. Financial and external operations that cannot be safely undone must use an authorized correction, reversal, or new-record flow rather than pretending the original event never occurred.

### 8.3 Audit and customer workspace
All auditable changes and operations must be recorded. Customer-related events must also be visible in the relevant customer's workspace, subject to data-access rules.

Audit records should capture, as appropriate:
- Actor and identity kind.
- Action and affected resource/scope.
- Timestamp.
- Before/after state or a safe reference to it.
- Approval decisions and approvers.
- Result/failure and relevant reason.
- Subsequent correction or rollback.

Displaying an event in a customer workspace must never reveal data the viewer is not authorized to see.

## 9. Order, inventory, logistics, and financial access

### 9.1 Logistics financial visibility
Before an order is marked **Shipped**, logistics may view the financial information needed for the shipment, including an invoice intended to accompany the goods.

Once the order is marked **Shipped**, logistics financial visibility is closed. It must not reopen merely because an operational status changes. Reopening is tied to an authorized financial change or issuance of a new invoice and must be audited.

### 9.2 Order state transitions
The system must prevent a shipped order from returning to earlier states such as New, Confirmed, or Ready to Ship. Correcting mistakes must use a distinct authorized correction flow rather than an invalid backward transition.

### 9.3 Partial shipment and return
Shipment and return operations must support line-item-level progress. For example, lines 1 and 2 may be shipped or returned while line 3 remains in inventory. The system records progress and confirmation per relevant line/stage.

### 9.4 Inventory and logistics handoff
For every goods movement—including new purchases, outbound shipments, and returns—the Inventory function records an inbound or outbound document.

Logistics then reviews and confirms the corresponding handoff. A movement is closed only when the inventory document and logistics confirmation match.

For a return, logistics confirms delivery back to the warehouse; Inventory then records the return receipt. Logistics confirmation alone does not replace the inventory receipt document.

### 9.5 Mismatch handling
If the inventory document and logistics confirmation disagree:
- The operation remains open and cannot be finalized.
- It is referred to the responsible manager or senior manager.
- Resolution follows that organization's staffing structure, manager responsibilities, and policies.
- Arshida provides configurable policy/approval tools rather than imposing a universal HR/ERP hierarchy.

### 9.6 Stage invoices
The financial invoice for each stage is closed when that stage is finalized. A closed invoice must not silently change because an operational status changes. Later financial changes must use an authorized financial adjustment or a new invoice, with an audit trail.

## 10. External integrations

Where the external system supports it, integration is bidirectional:
- Arshida sends an authorized operation over a secure connection.
- It receives and records the outcome, status, and subsequent changes.
- Neither system bypasses the other's security, authorization, or approval controls.
- Requests, responses, failures, and corrective actions are auditable.

A change being technically reversible in Arshida does not imply that a corresponding external or financial operation can be reversed directly.

## 11. Product boundary

Arshida provides advanced CMS capabilities and configurable operational workflows. It must not require every customer to adopt a fixed enterprise HR or ERP hierarchy. Managers and approval paths are defined by the organization's responsibilities and policy, within the platform's security invariants.

## 12. Implementation checklist and open specifications

This document records product decisions, not a claim that all behaviors are implemented.

Before a related feature is considered complete, implementation must specify and test:
1. The catalogue of fundamental changes and their approval requirements.
2. User creation, permission grant/change, promotion, demotion, suspension, restoration, and final-revocation workflows.
3. Banking-data scope, visibility, and retention policy.
4. Order-state machine, partial shipment/return states, inventory documents, matching rules, and mismatch handling.
5. Financial correction/invoice versioning and rules for reopening logistics visibility.
6. Notification channels, delivery timing, and retry behavior.
7. Safe rollback rules for dependent records and external side effects.
8. Alignment with the canonical modular-monolith, tenant isolation, and module-boundary rules.

Each implementation slice must follow `AGENTS.md` and `IMPLEMENTATION_PROTOCOL.md`: application-layer use cases, domain-owned rules, reversible migrations, central `identity_permissions` registry, server-side enforcement, auditability, module-boundary compliance, and tests for allowed, denied, and cross-tenant cases.

## 13. Acceptance criteria

- Ownership is immutable and cannot be granted through role or permission configuration.
- Responsibility templates and custom levels are manageable without exposing permission-table complexity to ordinary users.
- Sensitive operations and fundamental changes require the defined approval and audit behavior.
- Suspension blocks all operations; restoration and final revocation follow the defined authority and notifications.
- Content responsibility can be reassigned without losing historical attribution.
- Purchase history and issued invoices remain independent of content ownership and account removal.
- Logistics financial visibility follows the shipped-state rule.
- Partial shipments and returns require matching inventory and logistics records.
- Mismatches prevent closure and are resolved under the organization's own policy.
- Safely reversible technical changes support rollback for up to 30 days.
- The implementation remains a modular monolith and does not become a mandatory full ERP.


## 12. Implemented responsibility contract (October 2026)

The responsibility API now exposes a template catalog and application-append-only audit history in addition to custom definitions and reviewed assignments.

- GET /api/v1/identity/responsibility-templates returns curated templates, registered permission keys, missing keys, and readiness. A template is not silently weakened if a required permission is missing.
- POST /api/v1/identity/responsibility-templates/{templateCode} creates a site-local copy with optional scope and constraints.
- GET /api/v1/identity/responsibility-audit-events?limit=100 returns a tenant-scoped, newest-first audit feed (maximum 200).
- Definitions store a scope, constraints, origin, and version. Scope modes are all, assigned, and allowlist; constraints support amount, quantity, discount percentage, allowed status values, and expiration.
- Creation, assignment, approval, and revocation append audit events. The application exposes no update/delete operation for audit events.
- `AuthorizationService::allows()` intentionally excludes responsibility-derived grants because it has no resource context. `AuthorizationService::allowsForContext()` evaluates active responsibility grants against the supplied operation context and preserves deny precedence.
- `EnsurePermission` uses `allowsForContext()` and reads the context only from the server-side request attribute `authorization_context`; raw client input must never be copied into this attribute for authorization fields such as amount, discount, status, or assigned user.
- If no trusted context is supplied, `all`-scope responsibilities without constraints may apply; allowlist/assigned scopes and constraints that require missing fields fail closed. Each resource-specific handler must load the persisted resource and provide its authoritative context before relying on scoped responsibility grants. This integration is not yet complete for every business operation.
- The account-owner migration enforces a non-null owner reference, restricts deleting the owner identity while the account exists, and installs a database trigger preventing changes to `accounts.owner_user_id`. If an existing database contains a NULL owner reference, migration stops and requires verified manual reconciliation rather than inventing an owner.
- Built-in templates are starter patterns, not additional privilege. Refund request and approval are separate capabilities, and sensitive workflows must still enforce separation of duties.

This is the finalized backend contract for the current identity foundation. A dedicated React/TypeScript management interface and wiring the scoped evaluator into each resource-specific business operation remain separate implementation slices; neither is claimed complete by this backend change.


## 14. Implemented member deletion backend slice (2026-12-10)

- `DELETE /api/v1/identity/users/{userId}` is protected by the registered `identity.members.delete` permission.
- Deletion is retained/soft: the `users` row, original identity fields, user ID, SID, purchase references and audit references are not hard-deleted. The user status becomes `deleted`, `deleted_at` and `deleted_by_user_id` are recorded, and the account membership becomes `revoked`.
- Owner deletion is denied. An active Super Admin must first have authority revoked by the Owner; ordinary member deletion cannot bypass that authority workflow. Self-deletion through this administrative endpoint is denied.
- Active database sessions, remember-token state, password-reset tokens and Sanctum personal access tokens (when the table exists) are revoked.
- The current Content implementation transfers `content_pages.current_owner_user_id` to the immutable account Owner while preserving `author_user_id` and `content_page_author_history`. Every transfer is recorded in `content_page_ownership_history` with previous owner, new owner, actor, reason and timestamp. This slice covers the Content page aggregate currently present in the backend; it does not claim that unimplemented product, class, story, order or other future aggregates have transfer handlers.
- A separate `POST /api/v1/content/pages/{pageId}/ownership` operation, guarded by `content.pages.ownership.transfer`, lets an authorized member transfer a page to another active member in the same account without deleting the former owner. Repeating a transfer to the current owner is rejected as a no-op; the author record remains unchanged.
- `GET /api/v1/content/pages/{pageId}/ownership-history`, guarded by `content.pages.view`, returns the ordered transfer history with the previous owner, new owner, actor, reason and timestamp. Soft-deleted identities remain resolvable in those historical records.
- Personal Gallery assets are deliberately not transferred or deleted. The deletion audit records `personal_gallery_transferred=false`.
- Deleted identities remain available to authorized administrators through the member directory's `status=deleted` filter and the existing username-based member profile/history endpoint. The original username, name, email, deletion timestamp, deleting actor ID and activity log remain available internally.
- The current backend tree has no implemented Comments aggregate/table or comment-attachment contract. Public comment anonymization (`Anonymous` / `I don't know`) and comment-file ownership handling therefore remain unimplemented and must be completed with the Comments context rather than guessed through unrelated tables. Purchase and other financial records are preserved by retaining the identity, but no Commerce history-management behavior is claimed by this slice.
- Frontend work remains out of scope until the backend tests and CI are accepted.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
