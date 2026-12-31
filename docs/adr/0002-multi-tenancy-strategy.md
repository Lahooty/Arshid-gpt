# ADR 0002 — Single-Installation Website Boundary

- **Status:** Accepted — replaces the previous internal-tenant/account-isolation decision
- **Date:** 2026-12-10
- **Deciders:** Product Owner

## Context

Arshida is a CMS product installed independently for each website. One installation creates and operates exactly one website. The website may have a selected type and its own capabilities, settings, content, users, roles, permissions, media libraries, URL configuration, and operational records.

The previous architecture described one website per deployment while retaining a tenant/account/membership model inside the database. That model introduced unnecessary concepts: tenant IDs, account resolution, membership joins, tenant-scoped tables, and tenant-to-domain resolution. It also led to incorrect user deletion semantics such as removing a membership while leaving the user identity active.

## Decision

1. **One installation = one website = one database.** Each installation is an independent CMS instance.
2. **No multi-tenancy.** The application must not contain tenant identifiers, tenant context, tenant-scoped persistence, tenant registries, or tenant middleware.
3. **No multi-site or multi-domain support.** An installation has one canonical hostname for its one website. Domain configuration is a singleton website setting, not a hostname-to-tenant registry.
4. **No membership layer.** A user account exists within this installation. Roles, role assignments, permission overrides, groups, and activity records refer directly to the user and the installation's data.
5. **One immutable Owner.** The first successfully created user during /setup is recorded as the sole Owner of the website. Owner identity is stored on the singleton installation/site record and cannot be changed through ordinary user-management operations.
6. **Preserve website features.** Site type, identity/profile, regional settings, SEO, URL patterns, sitemap, content, comments, site media, personal media, notifications, audit history, and other website capabilities remain part of the one website. Removing tenancy must not remove these features.
7. **Preserve personal/site media separation.** Personal media belongs to its user; site media belongs to the website. This ownership boundary is independent of tenancy and remains enforced.
8. **Installation boundary is the data boundary.** The database itself isolates one website from every other installation. Application authorization still enforces user permissions and resource ownership within the installation.

## Migration and compatibility

The implementation must use forward Laravel migrations. Existing single-installation data must be preserved while converting tenant-scoped rows to installation-local rows. Before removing tenant columns or membership tables, migrations must verify that the database contains exactly one effective site/account and one canonical domain. If data is ambiguous, migration must stop with a clear error rather than silently discard or merge records.

The runtime refactor must remove tenant resolution and membership joins from authentication, authorization, user management, content, comments, media, settings, URL resolution, event/outbox processing, jobs, and reporting. No destructive data rewrite may be inferred from the current schema.

## Consequences

- The existing tenant/account/membership model is legacy implementation and must be removed through a coordinated backend refactor.
- A user deletion operation deletes/deactivates the user in this installation, revokes their credentials, preserves audit history, transfers eligible content ownership to the Owner, and never silently transfers or deletes the user's personal media.
- Roles and permissions remain flexible and installation-local.
- The configured canonical hostname serves the website directly; it does not select a tenant.
- Tests must validate single-site setup, unique Owner, direct user-role assignment, deletion lifecycle, permissions, canonical-host handling, and personal/site media separation.
- The previous ADR 0002 tenant isolation language and all normative documents must be aligned with this decision before implementation is considered complete.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
