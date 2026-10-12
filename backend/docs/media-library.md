# Media Library / Gallery

## Scope and isolation

The Asset bounded context exposes two logical libraries with separate ownership boundaries and distinct storage disks:

- `site`: shared site content media. Rows must have `owner_user_id = null` and are stored on `MEDIA_SITE_DISK`.
- `user`: private profile/avatar/cover media. Every row is scoped to the authenticated user's ID and stored on `MEDIA_USER_DISK`.

Both are additionally scoped to the account/tenant resolved server-side from `CurrentAccount`; tenant and owner IDs are never accepted as authorization inputs from clients. Do not use a shared disk root for the site and user libraries. Avatar selection must accept only an asset resolved through the user library.

## Storage and processing

Originals are immutable, private, and retained separately from generated derivatives. The schema supports versioned originals and variant records. Variant names are `thumbnail`, `medium`, `large`, and `original`. Production deployments should route heavy image/video processing to a queued job and use a private origin with signed delivery URLs or a CDN origin shield.

Intervention Image v3 is the selected image-processing adapter. Keep the processor behind the Asset application service so the underlying driver can be switched between GD, Imagick, and libvips. Do not watermark or recompress the immutable original. Regenerate variants from the clean original when profiles change.

## Alt text

An explicit `alt_override` wins. If it is blank, resolve the title/H1 of the linked page at render time through the Content context's public application contract; if no linked page exists, use the original filename without extension as the final fallback. Alt is not required at upload. Do not query Content tables from Asset.

## Watermarks

Levels: `random`, `hard`, `light`, `super_light`. Settings include text/logo source, opacity, size, margins, rotation, placement strategy and affected variants. Default site profiles may be overridden by folder- or user-scoped profiles. Permissions are checked server-side. Preview renders are ephemeral and must not create an asset/version until the user saves the profile.

## API

All endpoints are under `/api/v1/media` and require an authenticated session plus the named Asset permission:

- GET `/libraries/{site|user}/assets`
- POST `/libraries/{site|user}/assets` (multipart `file`, optional `folder_id`, optional `alt`)
- DELETE `/libraries/{site|user}/assets/{assetId}` (soft-delete)
- POST `/libraries/{site|user}/assets/{assetId}/restore`
- GET/POST `/libraries/{site|user}/folders`
- GET/POST `/watermark-profiles`

The first implementation slice establishes storage isolation, upload/list/trash/restore, folder creation, watermark profile persistence, and audit records. Derivative generation, drag/drop folder reorder, full-text indexing, live preview endpoint, and OpenAPI export must be completed and verified before declaring the module production-ready.
