# ADR 0012 — Context Data Ownership

- Status: Accepted
- Date: 2026-11-06
- Deciders: Product Owner

## Decision

1. The approved inventory remains exactly 22 contexts. Settings and Url are not additional contexts.
2. Logical ownership is based on domain responsibility and source-of-truth invariants, not current directory or controller namespace.
3. The current table register, 22 charters, API/controller map, job/command map and implementation evidence are recorded in `docs/context-ownership-and-charters.md`.
4. Settings concerns are distributed to the existing contexts: site type and country to Experience; locations, hours, holidays and site time settings to Scheduling; user preferences to Identity; measurement units to Inventory; business profile to CRM; site presentation identity and URL/routing to Website Builder; domain verification to Integration; editorial SEO defaults to Content.
5. URL identities, canonical paths, slug rules, redirects, short links, tombstones and sitemap policy are Website Builder-owned. Other contexts provide resource identities and lifecycle facts through contracts/events.
6. Existing Settings and Url code roots are transitional locations. This decision does not authorize code moves, table renames, schema changes, data migration or runtime behavior changes.
7. Outbox transport, cache and queue runtime persistence belong to Platform Infrastructure. Delivery records and consumer receipts belong to Integration. Notification delivery policy belongs to Notification. Permission registry and assignments belong to Identity.
8. Each current business table has exactly one owner. Cross-context references are identifiers; direct cross-context model access and joins are prohibited.
9. Contexts without vertical slices receive explicit charters and honest implementation status, not speculative APIs or tables.

## Consequences

- `docs/domain-model.md` points to the ownership register.
- Architecture tests validate the canonical 22, charter coverage, unique table ownership, migration table registration and API controller inventory.
- Code/schema moves require a separate approved implementation plan and tests.
- Phase 1 acceptance requires the ownership tests and full CI to pass on the final branch head.
