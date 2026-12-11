# Arshida Identity & Work Management — Architecture Design
**Status:** Historical conceptual design. Its membership and multi-site assumptions are superseded by ADR 0002; use the direct-user, single-installation rules below for implementation  
**Scope:** Conceptual model, user-management UX, authorization, ownership, human and AI identities  
**Repository branch reviewed:** `backend`  
**Implementation policy:** This document does not authorize code, schema, API, migration, or permission changes.

## 1. Product objective

Arshida must not reproduce the WordPress model of a small fixed list of roles (Administrator, Editor, Author, etc.) and a large, opaque matrix of checkboxes. Access should be modeled around the actual work of a business: organizational unit, responsibility, precise capabilities, scope, and—where necessary—approval or limits.

A person should see a focused work environment for the work they are assigned, not a generic admin panel full of unrelated menus and tables. Hiding a control is not authorization: every operation must be enforced by the backend.

## 2. Core design principles

1. **Work first, roles last.** Users are assigned responsibilities and capabilities, not merely a generic role label.
2. **Separate concepts.** Identity, organizational placement, responsibility, role, permission, scope, and approval authority are distinct.
3. **Least privilege by default.** A new member receives no operational capabilities until a responsibility is assigned.
4. **Templates and customization.** Arshida provides editable responsibility templates; a site Owner may create a custom responsibility.
5. **Task-oriented UX.** Use understandable forms, guided workflows, and capability summaries instead of exposing database-like permission tables to ordinary administrators.
6. **Backend is authoritative.** UI visibility is only a usability layer; server-side checks apply to API, jobs, integrations, and AI tools.
7. **Explicit high-risk handling.** Sensitive operations can require an approval workflow, an allowed range, or both.
8. **Installation isolation.** Each installation has one website and one database. Users, assignments, approvals, and audit records belong directly to that installation; there is no tenant or membership layer.
9. **No implicit elevation.** Names, numeric levels, organizational position, AI status, or a role label never grant authority by themselves.
10. **No speculative modules.** Implement this model incrementally as a vertical slice; do not create tables for every future business context at once.

## 3. Conceptual model

### 3.1 Identity and actor type

An **Identity** is the durable login/principal record. The identity type determines how it authenticates and what safeguards apply; it is not a job title.

- **Human identity:** a person who can authenticate through an approved human authentication flow.
- **Automation identity:** a non-human service principal for a narrowly defined integration or scheduled process.
- **AI agent identity:** a non-human principal for a registered AI agent/tool runtime.

Human, automation, and AI identities must not share credentials or masquerade as one another. An AI agent does not become a human user, Owner, or unrestricted administrator. Every non-human principal must have an explicit owner/operator, lifecycle state, allowed tools, and audit trail. AI actions use the same application contracts as human actions but are additionally constrained by agent policy and human-approval requirements.

### 3.2 Installation-local user identity

A user account belongs directly to the one website served by this installation. There is no site membership, tenant membership, invitation-based membership join, or cross-site identity resolution. A separate website requires a separate installation and database.

The user's account status, direct role assignments, group assignments, permission overrides, responsibility assignments, profile, and activity history are stored against the user's `user_id`. Suspending or deleting a user is an installation-local account lifecycle operation; it must preserve audit history and follow the defined content-ownership and personal-media rules.

### 3.3 Organizational units

An **Organizational Unit** represents how a business groups work, such as Sales, Marketing, Content, Warehouse, Logistics, Customer Support, Finance, or Administration. Units organize people and navigation; membership in a unit does not grant permissions on its own.

A site may rename, nest, add, or omit units. Arshida must not require every business to use a fixed organization chart.

### 3.4 Responsibilities

A **Responsibility Definition** describes a job/function in operational language, for example:

- SEO specialist
- Content writer/editor
- Warehouse operator
- Shipping and fulfillment coordinator
- Sales manager
- Customer support specialist

A responsibility combines:
- a name and purpose;
- optional organizational-unit association;
- a curated set of capabilities;
- allowed data scope;
- optional numeric/financial/quantity limits;
- approval rules for sensitive operations;
- template/custom origin, version, and status.

Responsibilities can be combined for a person. Avoid one role per possible combination: combining SEO + content writing must not require creating a new permanent role class.

### 3.5 Capability catalog

A **Capability** is a stable, machine-enforced action such as:

- `catalog.product.view`
- `catalog.product.content.update`
- `catalog.product.seo.update`
- `catalog.product.price.view`
- `catalog.product.price.update`
- `inventory.stock.view`
- `inventory.stock.record`
- `inventory.stock.adjust`
- `logistics.shipment.prepare`
- `logistics.shipment.dispatch`
- `orders.view`
- `orders.refund.request`
- `orders.refund.approve`
- `identity.members.view`
- `identity.members.invite`
- `identity.responsibilities.manage`
- `settings.site.type.change`

These are illustrative keys, not a finalized registry. The owning domain must define each capability's semantics, data scope, risk class, and tests. Avoid vague catch-all capabilities such as `manage_everything` for non-Owner users.

### 3.6 Scope and constraints

A capability answers **what action** is permitted; a scope answers **on which data**. Examples: assigned warehouse only, assigned orders only, products in a specific category, or all products in this site.

A constraint can narrow authority further: discount up to a defined percentage, stock adjustment within a quantity threshold, or access only to assigned records. Constraints must be evaluated by backend policy code, not just UI form validation.

### 3.7 Approval policy

An **Approval Policy** describes when an action needs approval, who can approve it, whether the requester may approve their own request, the required evidence, expiration, and the resulting audit record.

An **Approval Request** records the proposed operation and a reviewable summary. Approval must be bound to the exact operation/version being approved; changing the payload after approval invalidates the approval. Rejected, expired, withdrawn, and executed states must be explicit.

### 3.8 Audit trail

Record security-relevant events: invitation, activation/suspension, assignment changes, capability grants/revocations, constraint changes, approvals, failed privileged attempts, non-human actions, and ownership-related attempts. Include actor identity/type, active site, target, action, result, timestamp, correlation ID, and a safe before/after summary. Never log passwords, tokens, or secrets.

## 4. Authorization decision model

Authorization is evaluated in this order:

1. Authenticate the principal and determine its identity type.
2. Resolve the installation from the running application and its independent database; never accept a client-supplied tenant or site identifier.
3. Require an active user account.
4. Enforce the immutable Owner invariant for this installation.
5. Resolve default permissions from the user's roles, then apply explicit per-user permission overrides and additional assignments.
6. Apply data scope and constraints.
7. Apply risk policy: direct execution, bounded execution, or approval required.
8. Record the outcome and any state change in the audit trail.

### Deny and conflict behavior

- No matching grant means deny.
- An explicit deny overrides an ordinary grant when assignments conflict.
- A more specific scope may narrow access but must never silently broaden a broader grant.
- Owner-only capabilities are evaluated by the Owner invariant, not inherited from a responsibility, unit, group, level, wildcard, or AI policy.
- Unknown or unregistered capability keys fail closed.
- Missing policy configuration for a protected operation must not silently allow it.
- UI state never overrides backend authorization.

### Owner invariant

The installation's Owner is a unique, immutable relationship established by the one-time setup transaction. Ownership is not a transferable responsibility or role. A delegated capability does not transfer ownership or make its recipient an Owner.

The Owner may manage normal site responsibilities and assignments. No normal administrator, manager, custom responsibility, group, or AI agent can create another Owner, transfer ownership, or alter the authoritative Owner reference. Recovery or legal account succession, if ever required, must be a separate explicitly designed platform-level process—not a normal site permission.

The database and application must jointly enforce uniqueness and prevent accidental Owner loss. Deleting/deactivating the Owner identity must not silently null the Owner reference. The exact account deletion/recovery lifecycle remains a design decision to approve before implementation.

## 5. Sensitive operations: limits and approvals

Use risk classes as policy metadata rather than scattering special cases across controllers.

| Risk class | Example | Expected handling |
|---|---|---|
| Routine | Update SEO description; record package preparation | Execute directly if capability and scope allow |
| Bounded | Apply discount within permitted range; adjust stock within threshold | Execute directly only inside configured limits; outside the limit, deny or request approval |
| Approval-required | Large price change, large stock correction, refund, irreversible deletion | Create an approval request; execute only after a valid authorized approval |
| Owner-only | Change site type or other explicitly protected ownership-level setting | Owner is allowed; any exceptional delegation must be an explicit, narrowly registered, per-user capability and must not imply ownership |

Approval authority is separate from the ability to request an operation. A requester cannot approve their own request by default for high-risk actions. Policies can require a second distinct approver or more than one approval for especially sensitive actions.

## 6. User experience: no giant permission matrix

### 6.1 User-management landing page

Show people and non-human agents as separate, clearly labeled categories. Each entry should show name/identifier, type, status, organizational unit, responsibility summary, and last activity where available. Default actions should be task-oriented: invite/create, edit responsibilities, suspend, or review access.

Do not show a raw list of database tables, permission IDs, or every capability checkbox on the landing page.

### 6.2 Add a person / create an agent

Guided flow:
1. Select **Person** or **Automation / AI agent**.
2. For a person, enter identity/profile details and choose invitation or a secure initial-credential flow. Do not expose plaintext passwords or create accounts with a shared default password.
3. Choose organizational unit (optional).
4. Select one or more responsibility templates, or create a custom responsibility if authorized.
5. Review a plain-language access summary, scopes, limits, and any approval requirements.
6. Confirm and record the change in the audit trail.

Agent creation must additionally select the registered runtime/tool set, purpose, operator/owner, expiry/rotation policy, and explicitly permitted capabilities. Agent secrets are never displayed again after secure issuance.

### 6.3 Responsibility editor

Use grouped, searchable capability sections with plain-language descriptions and impact summaries, not one enormous all-permissions table. Example sections: Products, Pricing, Inventory, Orders, Shipping, Content & SEO, Customers, Reports, Site Settings, People & Access.

Offer a default template and a “Customize” path. Show the effective changes in human terms, e.g. “Can update product SEO; cannot change prices; can view assigned products only.” Advanced capability-level settings may exist behind a dedicated advanced view, but the default workflow remains understandable.

### 6.4 Person/agent access summary

For a selected identity, show:
- what they can do;
- which records/site areas they can access;
- limits that constrain actions;
- operations that require approval;
- where each access grant comes from;
- direct exceptions/denials and their reason.

Use a “Why can/can’t this person do this?” explanation based on the authorization decision trace, without exposing secrets or unrelated user data.

### 6.5 Settings navigation

Place user management under **Settings → People & Access** (or a reviewed equivalent), with separate views for People, Responsibilities, Organizational Units, Approval Rules, and Agents. These should be focused workflows, not a single screen containing every entity and permission.

## 7. Conceptual data model (not a migration specification)

The following are proposed concepts. They do not authorize creating all tables at once.

| Entity | Purpose | Main relationship |
|---|---|---|
| Identity | Authentication principal and identity type | One identity can have site memberships |
| Human Profile | Human-readable profile and contact fields | Belongs to a human identity; separate from site access |
| Site Membership | Identity's status within a site | Links identity to one site/account |
| Organizational Unit | Optional site-specific organization grouping | Can contain members and sub-units |
| Responsibility Definition | Reusable site-specific job/function | Has capabilities, scopes, constraints, and policy references |
| Responsibility Template | Arshida-provided starting point | Instantiates/copies a versioned definition into a site |
| Membership Responsibility | Assigns a responsibility to a member | Many-to-many; has effective dates and assigning actor |
| Capability Definition | Canonical capability registry | Owned/maintained by the relevant bounded context |
| Responsibility Capability | Capability grant/deny attached to a responsibility | Includes scope and constraint references |
| Member Capability Override | Explicit member-specific exception | Must record actor, reason, effect, and audit event |
| Approval Policy | Rules for a class of sensitive action | Scoped to site and action type |
| Approval Request | Review and decision for one proposed operation | Requester, approver(s), payload fingerprint, state |
| Agent Configuration | Agent purpose, tools, lifecycle, limits | Linked to non-human identity and responsible operator |
| Access Audit Event | Append-oriented security record | Scoped to site and actor/target |

### Persistence rules

- Site-owned records carry the agreed site/account key and use database constraints and indexes for tenant isolation.
- Foreign keys and uniqueness constraints must enforce invariants that can be expressed at the database layer.
- Avoid copying capability definitions into feature-specific permission tables. Maintain a central capability registry with explicit domain ownership and reversible migrations.
- Do not treat a generic `level`, role class, organizational unit, or `grants_all_permissions` flag as the authorization source of truth.
- Keep profile data, authentication credentials, site membership, and work assignment conceptually separate.
- Use append-oriented audit events for security-sensitive changes; ordinary mutable profile fields are not audit logs.

## 8. Human, automation, and AI boundaries

| Rule | Human | Automation | AI agent |
|---|---|---|---|
| Can have a human profile | Yes | No | No; has agent metadata |
| Requires site membership or explicit service binding | Yes | Yes | Yes |
| Can receive responsibility assignments | Yes | Narrow service responsibilities | Narrow agent responsibilities |
| Can authenticate as another identity | No | No | No |
| Can access raw database/SQL | No | No | No |
| Can receive Owner status through role assignment | No | No | No |
| Can execute only registered application contracts | Yes | Yes | Yes |
| Destructive/high-risk actions | Policy-controlled | Policy-controlled | Human approval where policy requires; no self-approval |

An AI-generated recommendation is not an authorization grant. Agent permission changes are performed by an authorized human and audited. Agent execution must include the initiating user/context when applicable, the agent identity, selected tool, permission decision, input/output summary, and result.

## 9. Conflict and gap audit against the current repository

This audit is based on the files currently readable from branch `backend`; it is not a claim that every migration or test has been inspected.

### Documented/currently visible

- `docs/security.md` defines tenant scoping, permission checks at backend boundaries, and a permission-controlled AI actor.
- `docs/owner-only-authorization.md` documents the `accounts.owner_user_id` Owner source of truth, `identity_memberships`, a central `identity_permissions` registry, per-user overrides, and an owner-only site-type capability.
- `backend/routes/api.php` exposes login/logout, current-user show/update, account view, the owner-only site-type permission endpoint, business profile, and site-settings endpoints.
- `UserController` only shows/updates the authenticated user's name. The reviewed route set does not expose general member invitation/creation, responsibility assignment, custom responsibility management, organizational units, approval workflows, or AI-agent administration.
- The repository README says the repository is a documentation/bootstrap recovery with no application code/schema/endpoints, while the roadmap and owner-only authorization document describe implemented identity, URL/SEO, and site-type work. **These status statements conflict and should be reconciled.**
- The domain model describes a long-term 23-context map and explicitly says not to implement all contexts speculatively.

### Design conflicts / risks to resolve before implementation

1. **Role-centric legacy concepts:** security documentation describes Owner/Admin/Manager/Operator/Viewer/Custom role classes, role levels, groups, wildcard grants, and permission overrides. These may remain as compatibility/persistence details only if they do not dictate the product UX or become the authorization source of truth. The new model should not expose a WordPress-like fixed role catalogue.
2. **Owner deletion invariant:** the documented authoritative field is `accounts.owner_user_id`. Its database nullability, deletion behavior, uniqueness, and transaction-level invariants must be verified against actual migrations before claiming immutable ownership is fully enforced.
3. **Site tenancy strategy:** current architecture/security docs describe shared PostgreSQL with `tenant_id`; the previously stated product requirement is a separate database per site, with independent domain, data, and media/storage. This is a material architecture conflict and must be resolved by an explicit ADR before implementing membership keys, constraints, or tenant repositories. This design does not silently choose either strategy.
4. **Capability registry completeness:** routes reference capabilities such as `business.profile.view`, `business.profile.update`, `settings.site.view`, and `settings.site.update`; the documented owner-only capability is `settings.site.type.change`. The complete registry, defaults, ownership, and tests must be audited before expanding access management.
5. **Permission precedence:** current documentation says explicit deny wins for ordinary conflicting role grants, while owner-only capabilities use a stricter direct per-user exception. The final evaluator must specify the precedence of membership status, capability grants, direct deny, scope, constraints, approval state, and owner-only policy without ambiguous wildcard behavior.
6. **Human vs AI identity:** current docs state that AI is permission-controlled but do not, in the reviewed sections, establish a complete persisted identity-type model and agent lifecycle. Do not represent an AI agent as an ordinary human account or rely on a prompt to enforce permissions.
7. **Approval and audit:** the reviewed API routes do not show a general approval engine or full grant/revoke audit workflow. These are design requirements, not completed features.
8. **Frontend:** the React admin UI is documented as not yet implemented. All user-management UX described here is a proposal, not an existing interface.
9. **Current data model and migrations:** before implementation, inspect every relevant migration, domain object, authorization reducer, middleware, and test. Do not infer the complete schema from documentation alone.

## 10. Decisions required before implementation

The following are intentionally unresolved and require explicit approval:

1. **Site isolation:** separate database per site versus shared database with tenant scoping. Reconcile product requirement with ADRs and existing code.
2. **Owner lifecycle:** immutable ownership, account deletion, compromised Owner recovery, and legal succession.
3. **Identity uniqueness:** global human identity reused across sites versus per-site credentials/identity records; determine email/phone uniqueness and invitation acceptance semantics.
4. **Capability ownership:** naming convention, domain ownership, scope vocabulary, risk classification, and lifecycle/deprecation rules.
5. **Direct overrides:** who can grant them, required reason, expiry, review/renewal, and whether any direct deny can override a grant in each risk class.
6. **Approval policy:** approver eligibility, self-approval, multi-approval, expiry, payload binding, cancellation, and execution retry semantics.
7. **Agent lifecycle:** operator responsibility, allowed tool registration, secret rotation, expiry/revocation, and mandatory human approval cases.
8. **Migration strategy:** how existing role/group/override records map to responsibilities and capability assignments without widening access.
9. **Default templates:** approve the initial template set only after reviewing actual workflows for content, SEO, sales, pricing, inventory, shipping, support, and finance.

## 11. Proposed implementation sequence after approval

No implementation begins until the model and the tenancy/Owner decisions are approved.

1. **Read-only audit:** inventory existing migrations, identity domain/application code, middleware/reducer, route permissions, tests, and CI status; produce a verified schema/permission matrix.
2. **ADR and contracts:** record approved identity, membership, Owner, capability, scope, and agent decisions. Define API contracts and failure semantics.
3. **Identity/membership vertical slice:** secure invitations/activation and membership lifecycle, with cross-site isolation tests.
4. **Capability catalog + evaluator:** migrate the registry, implement scope/constraint checks, and add allow/deny tests for all protected entry points.
5. **Responsibility templates/customization:** add responsibility definitions and assignments with audit events; no bulk permission matrix as the default UX.
6. **People & Access UI:** user/agent list, guided invite/create flow, responsibility editor, effective-access summary, and explainability.
7. **Sensitive operations:** implement one real bounded operation and one approval-required operation end-to-end, including replay/idempotency and audit.
8. **Agent identity slice:** only after human identity and permission evaluation are stable.
9. **Compatibility migration:** map existing assignments conservatively; no access may be widened by migration.
10. **Final verification:** tests for Owner invariants, cross-site isolation, unknown capabilities, scope limits, deny precedence, approval binding, agent containment, and audit completeness; CI must be observed green before claiming success.

## 12. Acceptance criteria

The design is ready to move to implementation only when:

- An SEO specialist can edit SEO fields without changing product prices or stock.
- A warehouse operator can record stock events but cannot edit price, discounts, user access, or site settings unless explicitly assigned.
- A shipping operator can act only on authorized shipments/orders and cannot access unrelated financial/customer data.
- A manager sees a comprehensible responsibility/access summary instead of a giant permission matrix.
- High-risk actions are either bounded by enforced limits or routed through an approval workflow.
- A human, automation, and AI agent cannot impersonate one another or bypass the same server-side policy.
- A role label, unit membership, wildcard, or UI toggle cannot grant Owner authority.
- Access decisions and privileged changes are auditable.
- Tenant/site isolation strategy is explicit and verified, not assumed.
- Existing data can be migrated without privilege escalation.
- No application code is changed until the human approves this model and the unresolved architecture decisions.

---
**Approval note:** This is a conceptual architecture proposal, not evidence that the listed entities, APIs, UI, approval workflows, or tests already exist.
