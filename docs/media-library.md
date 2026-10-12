# Asset / Media Library — implementation specification

## Scope and delivery slices

This feature is owned by `backend/app/Modules/Asset` and the Admin SPA. Arshida V1 remains a single-site deployment/account; “Site Media Library” means assets for that one site's content, not management of multiple websites.

- **Slice A — secure foundation:** separate Site/User asset records and storage prefixes, folders, tenant/account scoping, permissions, upload validation, audit trail, soft delete/restore, tests.
- **Slice B — image pipeline:** clean originals, responsive derivatives, WebP, crop/resize, version history, asynchronous processing, retry/idempotency.
- **Slice C — watermarking:** site default and folder/user presets; text/image; Random/Hard/Light/Super Light; per-derivative policy; live preview; reprocessing from clean originals.
- **Slice D — Admin UI/API contract:** separate library routes and pickers, bulk operations, search/filter, folder drag/drop, upload progress, OpenAPI docs.
- **Slice E — Identity profile integration:** profile avatar/cover references constrained to User Media Library through Identity-owned application contracts; never direct cross-context table access.

## Persistence model

Never create a single table containing both libraries with a `library_type` discriminator.

### Site library tables
- `site_media_folders`: id, parent_id nullable, tenant_id, name, slug, sort_order, timestamps, soft-delete fields; unique/index constraints scoped to tenant and parent.
- `site_media_assets`: id, tenant_id, folder_id nullable, uploaded_by_user_id, original_name, mime_type, extension, byte_size, checksum_sha256, width/height/duration nullable, storage_disk, original_path, processing_status, metadata JSONB, timestamps, soft-delete fields.
- `site_media_asset_versions`: id, tenant_id, asset_id, version_number, original_path, checksum_sha256, byte_size, created_by_user_id, created_at.
- `site_media_derivatives`: id, tenant_id, asset_id, version_id, variant (thumbnail/medium/large/original/webp/custom), mime_type, width/height, storage_disk, storage_path, checksum_sha256, watermark_preset_id nullable, status, created_at.
- `site_media_usages`: id, tenant_id, asset_id, content_type, content_id, usage_key, alt_override nullable, created_at. Content references are opaque contracts, not cross-context foreign keys/joins.
- `site_media_watermark_presets`: id, tenant_id, folder_id nullable, name, kind (text/image), level, text nullable, logo_asset_id nullable, config JSONB, is_default, timestamps. Logo references are validated as Site Media Library assets and must not be a user asset.
- `site_media_audit_events`: id, tenant_id, actor_user_id nullable, asset_id nullable, folder_id nullable, action, request_id nullable, metadata JSONB, created_at.

### User library tables
- `user_media_folders`: id, tenant_id, owner_user_id, parent_id nullable, name, slug, sort_order, timestamps, soft-delete fields.
- `user_media_assets`: id, tenant_id, owner_user_id, folder_id nullable, original_name, mime_type, extension, byte_size, checksum_sha256, width/height nullable, storage_disk, original_path, processing_status, metadata JSONB, timestamps, soft-delete fields.
- `user_media_asset_versions`: id, tenant_id, owner_user_id, asset_id, version_number, original_path, checksum_sha256, byte_size, created_at.
- `user_media_derivatives`: id, tenant_id, owner_user_id, asset_id, version_id, variant, mime_type, width/height, storage_disk, storage_path, checksum_sha256, watermark_preset_id nullable, status, created_at.
- `user_media_watermark_presets`: id, tenant_id, owner_user_id nullable, name, kind, level, text nullable, logo_asset_id nullable, config JSONB, is_default, timestamps.
- `user_media_audit_events`: id, tenant_id, actor_user_id nullable, owner_user_id, asset_id nullable, action, request_id nullable, metadata JSONB, created_at.

All account-owned rows are tenant scoped. Foreign keys remain inside their owning context/library where possible. Avoid cross-context joins. Use UUID/ULID identifiers consistently with the existing repository conventions after inspecting current models/migrations.

## Security invariants

- Distinct API prefixes: `/api/v1/site-media/*` and `/api/v1/user-media/*`.
- Distinct storage prefixes: `site-media/{tenant}/...` and `user-media/{tenant}/{owner}/...`; client cannot supply the storage key.
- Never trust `tenant_id`, owner IDs, storage paths, or target library type from client input.
- Validate real MIME/type and image decode; enforce configurable byte, pixel, and dimension limits; reject SVG/active content by default unless a separately reviewed safe sanitizer is introduced.
- Use private originals and short-lived signed URLs where content is not public. Public delivery is explicit.
- Profile avatar and cover assignment accepts only an asset ID resolved through the User Media application contract and checks owner/self or delegated permission.
- Upload, download, replace, restore, permanently delete, move, watermark change, derivative rebuild, and profile assignment are independently permissioned and audited.
- Soft delete does not immediately erase original bytes. Retention/purge runs asynchronously after the configured retention period and only after checking references.
- Bulk actions report per-item success/failure; partial failure must never be reported as all-success.

## Alt text

- Alt is required for every image usage in the editor workflow; an empty manual value cannot be saved.
- Alt is stored per usage key/page in `site_media_usages`; editing one usage must never mutate the same asset's other page usages.
- The server exposes `GET /site-media/assets/{assetId}/usages` so reuse detection and reusable Alt suggestions are based on persisted usage records, not client guesses.
- When configuring a usage, the UI presents exactly three choices: **استفاده از Alt قبلی**, **درج خودکار (استفاده از H1)**, and **درج دستی**. The previous-Alt choice is unavailable unless the server finds a prior non-empty Alt for the same asset.
- The H1 choice resolves the selected page from the Content repository on the server; it does not trust a client-supplied title. Manual Alt is trimmed and rejected when empty. Previous Alt is resolved by a tenant- and asset-scoped usage ID on the server.
- Manual entry offers browser autocomplete suggestions from that image's saved usage Alt values. Suggestions remain editable and do not automatically overwrite another usage.
- Never use filename alone as a required fallback, and never copy one page's H1 to all usages of the same image.

## Watermark model

Preset config is validated and versioned. Fields include opacity (0–1), scale or width/height, rotation, anchor/placement, edge padding, tile spacing, level, text/font/color or logo asset ID, enabled variants, and random seed/generation policy.

- Random: random placement per generated derivative job/version; record the seed/config revision so a derivative is reproducible for audit.
- Hard: large logo/text, configurable high opacity and repeated/tiled placement if enabled. Clearly label as deterrence, not guaranteed tamper-proofing.
- Light: medium scale and opacity.
- Super Light: small scale and low opacity.
- Do not mutate clean originals. Watermark policy applies only to selected generated variants; “Original” means the untouched source unless an explicitly separate protected-download rendition is requested.
- User-level presets apply only to that user's assets. Folder-level presets override site default only within Site Media Library. User presets never become site-wide defaults.
- Live preview is non-destructive and uses a preview derivative; saving settings queues regeneration and reports job status.

## API outline

- `GET /api/v1/site-media/assets`, `POST /api/v1/site-media/assets`, `GET/PATCH/DELETE /api/v1/site-media/assets/{id}`
- `POST /api/v1/site-media/assets/bulk`, `POST /api/v1/site-media/assets/{id}/restore`, `POST /api/v1/site-media/assets/{id}/versions`, `GET /api/v1/site-media/assets/{id}/versions`
- `GET/POST/PATCH/DELETE /api/v1/site-media/folders[/{id}]`, `POST /api/v1/site-media/folders/reorder`
- `GET/POST/PATCH /api/v1/site-media/watermark-presets[/{id}]`, `POST /api/v1/site-media/watermark-preview`, `POST /api/v1/site-media/watermark-presets/{id}/regenerate`
- Same relevant asset/folder/version endpoints under `/api/v1/user-media`, always owner scoped; user watermark presets do not expose site-level settings.
- `GET /api/v1/site-media/openapi.json` and `GET /api/v1/user-media/openapi.json` (or one combined OpenAPI document with distinct tags and security schemes).
- Cursor pagination for large libraries; server-side filtering by query, mime category, folder, dimensions, uploader/owner, date, processing state, and deleted state.
- All API keys and fields use snake_case as required by ADR 0004.

## Frontend

The requested target is React 19.3+ with TypeScript, Tailwind CSS and shadcn/ui, while the current frontend branch uses React 18 and Chakra UI. Treat the requested stack as an intentional frontend foundation change that must be recorded and validated, not as a cosmetic dependency swap. Keep the two library routes and pickers separate. Upload UI must show per-file progress/retry; folder drag/drop must be keyboard-accessible; watermark preview controls must be usable without saving.

## Future AI phase

AI image generation is explicitly out of the current scope. The Asset contract should allow a future source/provenance field and AI-generated assets, but do not add AI generation endpoints, model providers, prompt storage, or billing logic in this slice.


## Implementation status (2026-10-12)

The initial implementation is being developed on `feature/media-library-v1` in parallel with the Admin SPA. The migration `2026_10_12_000000_create_separate_media_libraries.php` is the source of truth for separate `site_media_*` and `user_media_*` tables; do not replace these with a shared table plus a library discriminator.

Implemented in the current branch:
- Separate site/user tables, private storage disks, tenant scoping, and owner scoping for user media.
- Upload validation using server-sniffed MIME types and configurable byte/dimension limits.
- Folder create, move/reorder, hierarchy-cycle prevention, soft delete/restore, and atomic bulk trash.
- Immutable source version records and queued derivative generation for thumbnail/medium/large/full-resolution WebP outputs.
- Four watermark levels with text or same-library logo source, opacity/size/margin/rotation/position settings, per-variant policies, preset CRUD, and derivative reprocessing from clean originals.
- Contextual Site Media Alt is stored per usage in `site_media_usages`; the Asset application resolver prioritizes an explicit non-empty override, then the page H1 supplied by the Content contract. It never treats the filename as meaningful Alt text; missing content context resolves to an empty value, while editor saves require a non-empty Alt.
- Identity-owned avatar/cover references validated through the Asset application contract; assignment accepts only images in the authenticated user's own User Media Library.
- Separate API prefixes and a generated OpenAPI 3.1 contract at `docs/openapi/media-library.yaml`.

Before production release, CI must be green and the remaining acceptance work must be verified: role-specific watermark enable/disable policy, end-to-end browser tests for upload/folder/restore/profile flows, authorization tests for cross-tenant and cross-user access, CDN delivery configuration, and a final migration/rollback review. The frontend upload progress currently reports completed files in the queue, not byte-level transfer progress. The live preview endpoint renders a temporary WebP from an image in the active library and does not persist the preview profile or mutate the original.
