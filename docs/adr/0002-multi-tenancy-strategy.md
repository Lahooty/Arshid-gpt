# ADR 0002 — Site Database Isolation Strategy

- **Status:** Accepted — supersedes the shared-database choice recorded in the original version of this ADR
- **Date:** 2026-10-09
- **Deciders:** Product Owner, Engineering

## Context

Arshida may serve independent sites such as a medical store, a corporate site, and a personal site. These are separate products/instances and must not share a database or a cross-site administrator identity. A common codebase does not imply shared user data.

## Decision

Each independent site has its **own database** and its own user/SID namespace. No site may query another site's database as part of ordinary request handling, and no shared administrator account is assumed across sites.

Within a single site database, existing `tenant_id` columns may remain as local domain/account scoping until the schema is simplified through separately reviewed migrations. Tenant/site context must still come from authenticated server-side context, never client-controlled identifiers.

Database-per-site is an isolation boundary, not a substitute for application authorization. Every protected operation must validate the authenticated user, effective permissions, data scope, and required approvals.

## Consequences

- Separate sites can be backed up, restored, and isolated independently.
- Provisioning, migrations, and connection configuration must target the correct site's database.
- Existing shared-database-oriented schema/docs must be reconciled before any production deployment; this ADR does not claim that provisioning or runtime connection routing is already implemented.
- PostgreSQL RLS is an optional future defense-in-depth measure within a site's database, not a requirement for cross-site separation.
