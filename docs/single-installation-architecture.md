# Single-installation architecture

**Status:** Target architecture for the 2027 first development round  
**Effective date:** 2027-01-01

## Product boundary

Arshida is deployed as one application installation, one website, and one application database. Multi-tenancy and multi-site hosting are not supported product capabilities.

This decision does not mean single-user software. The installation continues to support multiple user identities, roles, groups, permissions, responsibilities, content authors, and site administrators.

## Persistence rules

- Website-level configuration is stored in installation/site tables such as `site_profiles`, `site_settings`, `site_identities`, `site_domains`, `site_seo`, and `site_sitemaps`.
- User-owned media and site-owned media remain distinct ownership concepts.
- Tenant discriminator columns and tenant-leading indexes are removed only through ordered migrations.
- Installation-wide uniqueness must be checked before a tenant-scoped unique key is replaced.
- Existing rows, audit history, content, media, event/outbox history, and delivery history must be preserved. A collision must stop migration with an actionable error; it must never silently discard or arbitrarily merge records.

## Database conversion migrations

The single-installation conversion sequence includes the earlier 2026-12-11 migrations for site settings, URL/business profiles, measurement/permission overrides, responsibilities, media, automation, event bus, URL module, and identity. The 2026-12-12 migrations remove the tenant discriminator from activity logs and content history/content records while replacing tenant-leading indexes with installation-wide indexes.

The content conversion checks global slug uniqueness before changing the schema. If duplicate slugs exist, migration stops before changing content rows. The activity-log and content migrations do not delete audit or content rows.

## Verification status

Static PHP syntax validation passed for the reviewed ZIP snapshot. Full PHPUnit, PHPStan, and real-database migration verification remain required before release. The four database migration safety tests present in the Git branch but absent from the supplied ZIP must be retained and reconciled, not deleted.

## Release gate

Do not deploy until:
1. the complete test suite passes against a clean database;
2. the migration sequence passes against a representative legacy database backup;
3. duplicate-key failure paths are verified to leave all source rows intact;
4. backup and restore have been tested;
5. the final schema has no runtime dependency on tenant partitioning.
