# ADR 0002 — Account Data Isolation Strategy

- **Status:** Accepted — supersedes the shared-database choice recorded in the original version of this ADR
- **Date:** 2026-10-09
- **Deciders:** Product Owner, Engineering

## Context

Arshida V1 is a single-site product: one deployment/account configures and operates one website. It does not manage a collection of websites. The application still needs account/data isolation, but internal tenant scoping must not be interpreted as a multi-site CMS feature.

## Decision

Each Arshida deployment/account operates its one site's data and user/SID namespace. No cross-site database routing, site registry, shared cross-site administrator, or multi-site management workflow is part of V1.

Existing `tenant_id` columns may remain as internal account/data scoping within the single site's database until the schema is simplified through separately reviewed migrations. `tenant_id` is not a site identifier for selecting among multiple websites. Context must come from authenticated server-side membership, never client-controlled identifiers.

Database-per-site is an isolation boundary, not a substitute for application authorization. Every protected operation must validate the authenticated user, effective permissions, data scope, and required approvals.

## Consequences

- One deployment/account has one site's configuration and data boundary.
- Provisioning and migrations target that deployment's database; there is no per-request database switching among sites.
- Tenant-scoped schema elements are retained only for internal account/data isolation and must not grow into a multi-site registry.
- PostgreSQL RLS may be considered as defense in depth for internal data isolation.
