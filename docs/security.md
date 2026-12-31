# Security

Security model for Arshida: single-installation boundaries, authorization, AI containment, and change control.

## 1. Installation boundary

- One Arshida installation operates exactly one website and owns one independent database.
- There is no tenant ID, membership-based site access, tenant resolver, tenant-scoped row model, or cross-site administration.
- The database boundary separates installations. Within an installation, authentication, permissions, resource ownership, and explicit approval rules protect data.
- The website has one canonical hostname. Hostname configuration does not resolve or select a tenant.
- Personal media and site media remain separate ownership domains. A user's personal gallery is not part of the site's shared media library.

## 2. Authentication & authorization

- Identity context owns authentication via Laravel Sanctum (ADR 0003).
- Authorization is permission-based, checked at application entry points and API boundaries, not only in UI components.
- Permissions are explicit, named, installation-local, and auditable. The AI agent operates under its own explicit permission set.
- Role classes and role labels are descriptive authorization inputs; they never establish ownership by themselves.
- Owner-only permissions are non-inheritable: role, group, level, and wildcard grants cannot confer them. The authenticated website Owner is resolved from the singleton installation/site record.
- A non-owner receives an owner-only permission only through an explicit per-user override created by the Owner. Grant/revoke APIs must independently verify Owner identity server-side.
- The site-type capability settings.site.type.change is owner-only by default. See owner-only-authorization.md for endpoint contract, UI behavior, and limitations.

## 3. AI containment

- AI is a permission-controlled Copilot/Agent, not a superuser.
- The agent acts only through registered, permission-gated tools mapped to application contracts.
- Never expose unrestricted database access, raw connection strings, arbitrary SQL, direct table access, or endpoints that accept query descriptors.
- Every AI action is authenticated, permission-checked, and recorded in the AI audit trail.
- AI-proposed migrations, deployments, or destructive actions require human approval.

## 4. Data protection

- Secrets in environment/configuration management only; never in code or logs.
- Passwords/keys hashed with modern algorithms; provider keys/token material encrypted at rest.
- Encryption in transit everywhere (HTTPS/TLS); database encryption at rest per deployment policy.
- Input validation at the boundary; parameterized queries throughout.

## 5. Change control

- No production deployment without human approval.
- No production database modification outside the application. All schema changes via Laravel Migrations, reviewed and versioned.
- Critical tests are never deleted or weakened to make CI pass.

## 6. Immutable Owner and permission-complete features

The first successfully created website records exactly one immutable Owner in its singleton installation/site record. Ownership is unique and cannot be transferred by ordinary product functionality. The site record—not role class, level, system flag, wildcard permission, group membership, or UI state—is the only Owner authority. The real Owner has full control; a non-owner cannot gain Owner-level control by receiving an Owner-class role.

Each feature must register its permissions through a reversible migration in the shared identity_permissions registry, document its default/delegation rules, enforce authorization server-side on every protected operation, update the permission-matrix contract, and include allowed/denied/unauthorized-resource tests. UI state alone never secures an endpoint.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
