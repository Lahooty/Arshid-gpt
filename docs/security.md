# Security

Security model for Arshida: tenancy, authorization, AI containment, and change control.

## 1. Tenancy (rules 8–9)

- Every tenant-owned row carries `tenant_id`, with composite constraints/indexes enforcing scope.
- Tenant identity is resolved from the **authenticated membership/context** and bound at the application layer; repositories apply tenant scoping automatically.
- Client-supplied tenant ids (headers, body fields, route params) are untrusted hints at most — never the source of tenant identity.
- Cross-tenant access attempts return indistinguishable 403/404 responses and are logged.
- Tenant isolation has dedicated automated tests for every tenant-owned operation.

## 2. Authentication & authorization

- Identity context owns authentication via **Laravel Sanctum** (ADR 0003); token lifecycle is designed during the Identity vertical slice.
- Authorization is permission-based, checked at application entry points and API boundaries, not only in UI components.
- Permissions are explicit, named, tenant-scoped, and auditable. The AI agent operates under its own explicit permission set.
- Role classes include Owner, Admin, Manager, Operator, Viewer, and Custom. A role level is descriptive/hierarchical metadata, not proof of ownership.
- **Owner-only permissions are non-inheritable:** role, group, level, and wildcard grants cannot confer them. The authenticated site Owner is resolved from `accounts.owner_user_id` for the active tenant.
- A non-owner receives an owner-only permission only through an explicit per-user override created by the site Owner. Grant/revoke APIs must independently verify Owner identity server-side.
- The site-type capability `settings.site.type.change` is owner-only by default. See [Owner-only Authorization and Permission Levels](owner-only-authorization.md) for endpoint contract, UI behavior, and limitations.

## 3. AI containment (rules 12–14)

- AI is a **permission-controlled Copilot/Agent, not a superuser.**
- The agent acts only through registered, permission-gated tools mapped to application contracts.
- **Never:** unrestricted database access, raw connection strings, arbitrary SQL, direct table access, or endpoints that accept query descriptors.
- Every AI action is authenticated, permission-checked, and recorded in the AI audit trail (who/what prompted, tool invoked, inputs, outputs, outcome).
- AI-proposed migrations, deployments, or destructive actions require human approval (rules 15–16).

## 4. Data protection

- Secrets in environment/configuration management only; never in code or logs.
- Passwords/keys hashed with modern algorithms (bcrypt/argon2id as applicable); provider keys/token material encrypted at rest.
- Encryption in transit everywhere (HTTPS/TLS); database encryption at rest per deployment policy.
- Input validation at the boundary; parameterized queries throughout (Eloquent/Query Builder — no raw interpolated SQL).

## 5. Change control (rules 15–18)

- **No production deployment without human approval.** GitHub Actions pipelines implement this as a required approval gate.
- **No production database modification outside the application.** All schema changes via Laravel Migrations, reviewed and versioned (rules 16–17).
- **Critical tests are never deleted or weakened** to make CI pass (rule 18); CI failures block merge.

## 6. Operational security

- Dependency updates monitored; images built from pinned, scanned bases (Docker).
- Logs contain no credentials, tokens, or PII beyond what policy allows; correlation/trace ids propagate for auditability.
- Backups and restore procedures are defined in `infrastructure/` when implemented.
