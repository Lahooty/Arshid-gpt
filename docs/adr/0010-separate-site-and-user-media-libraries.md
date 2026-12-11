# ADR 0010 — Separate Site and User Media Libraries

- **Status:** Accepted
- **Date:** 2026-10-12
- **Deciders:** Product Owner, Engineering

## Context

Arshida's account profile and avatar need a durable media foundation. Site content media and user-owned profile media have different access, retention, visibility, watermark, and lifecycle rules. A UI-only separation or a shared table with a `library_type` flag is not sufficient.

## Decision

1. Implement media management inside the existing **Asset bounded context** as a modular-monolith vertical slice; do not introduce a new deployable or a multi-site registry.
2. Keep **Site Media Library** and **User Media Library** separate at the persistence, storage namespace, API route, authorization, and UI levels. Use separate domain aggregates/tables and storage prefixes. Do not use a shared media table with a type discriminator.
3. Site media belongs to the one installation. User media belongs directly to one authenticated user through `owner_user_id`. Site operations are installation-wide; personal media operations are owner-scoped. Never accept a client-supplied owner ID or storage path as authority.
4. Avatar and profile-cover references may point only to assets in User Media Library. Identity integration must use an explicit application contract/event; Asset must not read or join Identity tables directly.
5. Preserve immutable clean originals. Derivatives, crops, WebP variants, and watermarked variants are generated from the clean original. Never burn a watermark into the only source copy. Removing/changing a watermark means regenerating derivatives from that source, not reversing a flattened image.
6. Alt text override is optional. Effective alt is resolved per usage: explicit override first, otherwise the H1/title of the page/content object at the point of rendering, otherwise empty. Do not persist a page-specific H1 as a global asset alt because one asset can be used on multiple pages.
7. Watermark presets are configurable as Random, Hard, Light, and Super Light. “Hard” is a deterrence measure, not cryptographic protection; a displayed raster watermark cannot be guaranteed impossible to remove.
8. Storage is accessed only through a storage adapter compatible with local storage initially and S3/MinIO later. CDN URLs are generated through a URL/asset-delivery contract, never stored as the canonical object identity.
9. Every operation is permission-gated and auditable. Register permissions in the central Identity permission registry; do not create a separate media permission system.
10. The implementation follows the existing DDD layers, Laravel migrations, and module-local unit/feature tests.

## Consequences

- Site and user media are independently queryable, deletable, retained, and authorized.
- User avatars cannot leak into the site content picker, and site content cannot be selected as a profile avatar.
- Original bytes remain available for safe reprocessing; generated derivatives can be invalidated and recreated.
- Watermark configuration changes require explicit derivative regeneration and audit events.
- Frontend library views can evolve independently while sharing visual primitives and API conventions.
