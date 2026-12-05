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
- `user_media_folders`: legacy schema retained for compatibility only; User Media Library has no folder-management API or folder assignment.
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
- Returning a User-origin Site asset to User Media requires a persisted User → Site lineage and the independent `user_media.assets.restore_original_owner` permission. Importing a native Site asset is a separate operation: only its original uploader may import it into their own personal gallery, and only with `user_media.assets.import_site_asset`. Original-owner identity and lineage IDs are read from persisted lineage records in both transfer directions; asset metadata is never an ownership authority.

## Alt text

- `alt_override` is nullable and optional on the asset usage/reference, not necessarily globally on the asset.
- Effective alt precedence: manual usage override → content H1/title supplied by Content contract → empty string.
- A manually entered empty string is distinguishable from “no override” if accessibility requires intentional decorative-image semantics; use a separate override flag or a tri-state value.
- Never use filename alone as the required fallback, and never copy one page's H1 to all usages of the same image.

## Failed media processing retry policy

- `error_handling.retry_count` is the number of additional attempts after the first conversion attempt (0–5), applied to video, audio, and document conversion through the shared conversion service.
- Retries are bounded and use exponential delays starting at 100 ms and capped at 2 seconds. The configured retry count is ignored when error handling is disabled.
- Only executor failures are retried. Unsupported formats, invalid source data, and output-signature validation failures are not retried because repeating deterministic validation failures cannot repair the input.
- Every attempt uses the same isolated temporary workspace and output target; the canonical asset is persisted only after conversion output passes signature validation. Exhausted retries follow the existing configured failure action (`keep_original` or `reject_upload`).

## WebP conversion and duplicate handling

- Supported raster uploads (JPEG, PNG, BMP, WebP, and GIF) are decoded and converted to WebP before delivery. Animated GIF must become an actual animated WebP sequence, never a flattened still image. The conversion preserves every frame in order, frame delays, loop count (including infinite looping), and transparency; dimensions are scaled proportionally within configured limits. The encoder verifies the output frame count. The configured default frame ceiling is 150 and must be tested at that boundary. Imagick with animated WebP delegate support is a required runtime dependency. SVG and active content remain rejected.
- The uploaded source exists only in the request's temporary processing area. The canonical final output is stored once after its bytes and MIME are verified; the persistent source copy and redundant initial WebP derivative are not created. The source checksum and source byte size are retained for exact duplicate detection and audit. The browser must release its local upload only after it receives a successful API response; the backend cannot detect whether the browser actually received that response.
- checksum_sha256 identifies the canonical stored output and source_checksum_sha256 identifies the exact uploaded bytes. Duplicate matching uses only the source checksum and is scoped to the same library and tenant; User Media Library matching is additionally scoped to the owner. Visually similar but byte-different images are not treated as exact duplicates.
- Idempotency keys are recorded separately from assets and bound to the source checksum. Reusing the same key with the same bytes returns the prior asset; reusing it with different bytes returns a conflict. The settings row is locked while duplicate/idempotency checks and asset creation run to prevent concurrent duplicate records.
- Site Media and User Media each use independent settings scopes. Both libraries expose editable MIME allow-lists (images, video, audio, documents, and supported fonts), overall and per-category file-size limits, image dimensions and PPI, WebP quality, GIF frame limits, storage quota, and retention settings. Database defaults are initial values, not permanent policy locks. An empty or uninitialized MIME allow-list resolves to the supported MIME set returned by the settings API. User Media upload and replacement enforce the owner-scoped settings instead of a hard-coded 200 KB, JPEG/PNG-only, or 72–150 PPI policy.
- Private media downloads include X-Robots-Tag: noindex, nofollow, noarchive. This is an indexing directive, not an access-control substitute; the library and download routes remain authenticated and permission-checked.

## Placement-specific Alt workflow

- Alt is stored on `site_media_usages` for each content placement, keyed by tenant, asset, content type, content ID, and usage key. Reusing one image on another page does not overwrite the first page's Alt.
- `GET /api/v1/media/site/assets/{assetId}/usages` returns previous placements and reusable Alt values.
- `POST /api/v1/media/site/assets/{assetId}/usages/alt` accepts `alt_mode` = `previous`, `h1`, or `manual`. Previous mode reuses a selected prior usage Alt; H1 mode resolves the page title through the Content application contract; manual mode requires non-empty text.
- Every save is tenant-scoped, independently permission-checked, uniquely constrained per placement, and recorded in the Site Media audit trail. The legacy asset-level Alt field remains for compatibility; page rendering must use the placement-level usage Alt.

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
- Same relevant asset/version endpoints under `/api/v1/user-media`, always owner scoped; User Media folder management is intentionally disabled and user watermark presets do not expose site-level settings.
- `GET /api/v1/site-media/openapi.json` and `GET /api/v1/user-media/openapi.json` (or one combined OpenAPI document with distinct tags and security schemes).
- Cursor pagination for large libraries; server-side filtering by query, mime category, folder, dimensions, uploader/owner, date, processing state, and deleted state.
- All API keys and fields use snake_case as required by ADR 0004.

## Frontend

The requested target is React 19.3+ with TypeScript, Tailwind CSS and shadcn/ui, while the current frontend branch uses React 18 and Chakra UI. Treat the requested stack as an intentional frontend foundation change that must be recorded and validated, not as a cosmetic dependency swap. Keep the two library routes and pickers separate. Upload UI must show per-file progress/retry; folder drag/drop must be keyboard-accessible; watermark preview controls must be usable without saving.

## Future AI phase

AI image generation is explicitly out of the current scope. The Asset contract should allow a future source/provenance field and AI-generated assets, but do not add AI generation endpoints, model providers, prompt storage, or billing logic in this slice.

## Media error and operation coverage audit

All media-specific failures should use one response envelope with a stable machine code, Persian user message, and request ID. Structured details may be added for cases such as in-use assets, but must not replace the common envelope.

### Error cases that must remain supported

| Code / case | Persian message |
|---|---|
| UPLOAD_INVALID | فایل بارگذاری‌شده معتبر نیست. |
| FILE_TOO_LARGE | حجم فایل از حداکثر مجاز بیشتر است. |
| FILE_TYPE_NOT_ALLOWED | فرمت این فایل پشتیبانی نمی‌شود یا در تنظیمات کتابخانه مجاز نیست. |
| FILE_REJECTED_SECURITY | این فایل به دلایل امنیتی پذیرفته نشد. |
| FILE_CORRUPTED | فایل قابل شناسایی یا پردازش نیست. |
| FILE_PROCESSING_FAILED | پردازش فایل انجام نشد؛ لطفاً دوباره تلاش کنید. |
| IMAGE_DIMENSIONS_EXCEEDED | ابعاد تصویر از حداکثر مجاز بیشتر است. |
| IMAGE_PPI_INVALID | وضوح چاپ تصویر باید در محدوده مجاز تنظیمات باشد. |
| IMAGE_PROCESSING_FAILED | تبدیل تصویر به WebP کامل نشد؛ لطفاً دوباره تلاش کنید. |
| IMAGE_ANIMATION_LOST | حفظ فریم‌های تصویر متحرک انجام نشد. |
| FILE_SAVE_FAILED | ذخیره فایل با مشکل مواجه شد؛ دوباره تلاش کنید. |
| STORAGE_QUOTA_EXCEEDED | سهمیه فضای ذخیره‌سازی حساب کافی نیست. |
| IDEMPOTENCY_KEY_INVALID | درخواست بارگذاری معتبر نیست. |
| IDEMPOTENCY_KEY_REUSED | این کلید قبلاً برای محتوای فایل دیگری استفاده شده است. |
| IDEMPOTENCY_ASSET_UNAVAILABLE | فایل مرتبط با درخواست قبلی دیگر در دسترس نیست. |
| FOLDER_NOT_FOUND | پوشه موردنظر پیدا نشد. |
| FOLDER_SYSTEM_PROTECTED | امکان حذف پوشه سیستمی وجود ندارد. |
| FOLDER_NOT_EMPTY | ابتدا فایل‌ها و زیرپوشه‌های این پوشه را تعیین تکلیف کنید. |
| ASSET_NOT_FOUND | فایل موردنظر پیدا نشد یا در دسترس نیست. |
| ASSET_FILE_MISSING | فایل ذخیره‌شده در دسترس نیست. |
| ASSET_DERIVATIVE_MISSING | نسخه WebP تصویر در دسترس نیست. |
| ASSET_SYSTEM_PROTECTED | امکان حذف فایل سیستمی وجود ندارد. |
| ASSET_IN_USE | امکان حذف وجود ندارد؛ این فایل در محتوای دیگری استفاده شده است. |
| SETTING_MIME_NOT_ALLOWED | یکی از فرمت‌های انتخاب‌شده قابل پشتیبانی نیست. |
| IMAGE_PPI_POLICY_INVALID | حداقل PPI نمی‌تواند از حداکثر PPI بیشتر باشد. |

### Additional required cases not yet backed by complete endpoints

The following cases remain part of the product error contract and must not be silently dropped when the related operations are implemented:

- ASSET_LOCKED: امکان انتقال یا تغییر فایل در وضعیت فعلی وجود ندارد.
- ASSET_PURGE_BLOCKED: حذف دائمی فایل تا تعیین تکلیف وابستگی‌ها و پایان دوره نگهداری مجاز نیست.
- ASSET_USAGE_LOOKUP_FAILED: بررسی محل‌های استفاده از فایل انجام نشد؛ حذف متوقف شد.
- PROFILE_NAME_MISSING: نام و نام خانوادگی معتبر برای ساخت متن جایگزین پروفایل ثبت نشده است.
- VERSION_NOT_FOUND: نسخه موردنظر پیدا نشد.
- VERSION_RESTORE_FAILED: بازیابی نسخه فایل انجام نشد.
- VERSION_DELETE_LAST_VALID: امکان حذف آخرین نسخه معتبر فایل وجود ندارد.
- BULK_OPERATION_PARTIAL: برخی فایل‌ها پردازش نشدند؛ نتیجه هر فایل جداگانه مشخص است.
- RETRY_NOT_ALLOWED: تکرار این عملیات در وضعیت فعلی مجاز نیست.
- STORAGE_PHYSICAL_DELETE_FAILED: حذف فیزیکی فایل کامل نشد و وضعیت آن نیازمند بررسی است.
- CONNECTION_LOST: ارتباط با سرور قطع شد.
- SERVER_ERROR: عملیات انجام نشد؛ شناسه پیگیری را بررسی کنید.

### Operation coverage

The controller exposes listing, upload, download, usage history, per-usage Alt editing, metadata update, soft delete, restore, folders, settings, and retention-based physical purge.

Bulk operations:
- `POST /api/v1/media/{library}/assets/bulk-delete` accepts 1–100 unique `asset_ids`.
- `POST /api/v1/media/{library}/assets/bulk-restore` accepts 1–100 unique `asset_ids`.
- `POST /api/v1/media/{library}/assets/bulk-move` accepts 1–100 unique `asset_ids` and a present nullable `folder_id`; null moves assets to the library root.
- Each asset is processed in its own transaction and receives an individual result. HTTP 207 indicates one or more item failures; the response summary separates succeeded, failed, and skipped items.
- All operations use tenant-scoped asset queries; User Media additionally scopes to the owner. System assets are protected. Site assets with usage references cannot be bulk-deleted. Restore verifies the original and required WebP derivative files. Move validates the destination folder and writes an `asset.moved` audit event.

Version history and restore:
- `GET /api/v1/media/{library}/assets/{assetId}/versions` returns the current revision plus historical revisions; history is tenant scoped and User Media is additionally owner scoped.
- `POST /api/v1/media/{library}/assets/{assetId}/versions` replaces an asset with a validated file of the same detected MIME type. The previous canonical file is copied and checksum-verified before the asset pointer changes. User Media replacement enforces the owner-scoped overall and per-category size settings, including the processed output size.
- `POST /api/v1/media/{library}/assets/{assetId}/versions/{versionId}/restore` verifies the stored version checksum, snapshots the current file, then restores into a new current storage path. Restoring never deletes the selected historical version.
- Replacement and restore invalidate stale derivative records and remove their physical files after the database transaction. Both operations write dedicated audit events and use the existing update permission.
- If storage or database work fails, newly written files are cleaned up and the active asset record is not changed. A version file that is missing or fails checksum verification cannot be restored.

Version deletion:
- `DELETE /api/v1/media/{library}/assets/{assetId}/versions/{versionId}` soft-deletes one historical revision; current asset bytes are never targeted.
- The caller needs the independent `site_media.assets.versions.delete` or `user_media.assets.versions.delete` permission. Site and User library ownership scopes are enforced separately.
- The original version file must exist and match its SHA-256 checksum before scheduling deletion. At least one other valid historical version must remain.
- A deleted version row and its file are retained for exactly 30 days. A delayed job rechecks tenant/owner scope, the retention deadline, remaining valid history, file existence, and checksum before physically deleting the file and row.
- Audit events record `asset.version_delete_scheduled`, `asset.version_deleted`, and blocked purge outcomes. A failed checksum or storage operation never silently removes the database record.
- Deleted versions are hidden from history and cannot be restored while in the retention state. The current revision is not affected.

Rename and copy remain future work. The dedicated bulk routes use the existing delete, restore, and update permissions respectively. Validation and unexpected errors continue through the shared media error envelope.

## Permanent purge

- A trashed asset can request permanent purge through `DELETE /api/v1/media/{library}/assets/{assetId}/purge`.
- The operation requires the dedicated `site_media.assets.purge` or `user_media.assets.purge` permission.
- The default retention period is 30 days and can be configured per account from media settings with `trash_retention_days` (1–365 days).
- The request queues a purge job for the end of the retention period. The job rechecks tenant/owner scope, soft-delete state, system protection, Site Media usage references, and watermark-logo references before deleting any bytes.
- The job removes the asset original, all version originals, and every derivative from their recorded storage disks. If any physical delete fails, database rows remain so the operation can be retried; already-missing files are treated as successfully removed.
- The audit trail records `asset.purge_scheduled` and `asset.purged`. Idempotency records remain as tombstones so a previously used request key cannot silently create a different asset.



## Canonical storage path migration

The command \`php artisan media:storage-migrate\` runs a read-only dry run unless \`--apply\` is supplied. It processes Site Media and User Media separately, including original files, historical versions, and derivatives.

Canonical layouts:

- Site: \`site-media/{tenant}/{category}/{YYYY/MM}/\`
- User: \`user-media/{tenant}/{owner}/{category}/{YYYY/MM}/\`
- User avatars: \`user-media/{tenant}/{owner}/avatars/{YYYY/MM}/\`
- Historical versions and derivatives are stored below their respective \`versions/\` and \`derivatives/\` subdirectories.

Example execution:

\`\`\`bash
php artisan media:storage-migrate --library=all --batch=100
php artisan media:storage-migrate --library=all --batch=100 --apply
\`\`\`

Use \`--library=site\` or \`--library=user\` to isolate a library, \`--after-id=N\` to resume after an asset ID, and \`--target-disk=media_private\` to select the destination disk. Each source file is checked for existence and SHA-256; a copied destination is re-hashed before the database pointer and disk are changed in a transaction. Existing canonical paths are skipped on reruns. Every changed reference is audited. The source file is retained and this command never performs source cleanup.

A dry run validates the source records and reports the number of eligible file references; it does not copy files, write audit rows, or change database pointers. Apply only after reviewing the dry-run report. Production execution requires the application environment to have access to both the configured source disks and the destination disk.


## Backend transfer, bulk-operation and ownership hardening

The current implemented route family is `/api/v1/media/{library}`, where `library` is `site` or `user`. The older route outline above is a target contract, not the current route map.

- User Media Library is folderless at the API boundary. User folder listing/creation/deletion, folder filtering, and folder moves are rejected; the legacy user-folder schema remains for compatibility and is not exposed as a feature.
- Site Media Library exposes `GET /api/v1/media/site/folders`. The response is a tenant-scoped flat folder list with `id`, `parent_id`, `name`, `slug`, and `sort_order`, which is sufficient to construct the destination folder tree. Transfer endpoints validate the destination folder again inside the transfer service.
- Ordinary bulk delete is a soft delete, schedules physical purge after the configured retention window (30 days by default), and restore endpoints reject requests after that deadline even if a queue worker has not run yet. Hard delete is separately permissioned through `user_media.assets.purge` / `site_media.assets.purge`, distinct from ordinary soft-delete permission. Bulk hard delete queues physical purge with retention bypass only after per-asset reference and authorization checks.
- User-to-Site transfer derives the source owner from the persisted asset row, never from the client-supplied owner ID. Bulk transfer repeats owner, tenant-membership, and permission checks independently for each asset and groups reports by each original owner.
- Site-to-User return is a Move action for assets with User Media lineage. The destination owner is derived server-side from persisted original-owner lineage (or the persisted uploader for native Site assets); client-supplied destination owner IDs are ignored. The UI action is presented as moving the file to its personal gallery, not as a generic Restore operation. Returning a User-origin asset writes a mandatory outbox notification to the original owner.
- Site-to-User transfer records the operation actor separately from the destination owner. A Site asset whose lineage identifies a User Media original can only be restored to that original owner. Restoring to another user's library requires `user_media.assets.restore_original_owner` and `user_media.assets.view_all`; the service independently enforces the original-owner invariant.
- `media_asset_transfer_lineages` records source/destination library and asset identities, original owner, actor, operation, and request ID without foreign keys to source assets. The migration backfills lineage records from existing transfer metadata before enabling the unique constraint. A stable SHA-256 lineage key and a unique tenant/lineage/destination-library constraint prevent duplicate destination copies under retries and concurrent requests. Repeating the same source/operation returns the existing destination; a conflicting lineage operation is rejected.
- Bulk delete, restore, hard delete, and User-to-Site transfer produce per-file results and aggregate counts. User-owned batch operations also write an owner-scoped batch audit record and a mandatory notification event. Notifications carry the batch/message ID, event timestamp, actor ID/name, operation, summary, and per-file outcomes; inactive former members are not retried indefinitely by the notification consumer.
- User Media list filtering supports `q`, `type`, `from`, `to`, `sort`, `direction`, `per_page`, and `with_deleted`. Name/size/date sorting is server-side; document MIME filtering includes common Office formats as well as PDF/text/CSV.

Permission assignments remain external to the migration: registering `user_media.assets.restore_original_owner` does not automatically grant it to any role or user.


## Image derivative regeneration

- The Artisan command `php artisan media:derivatives-regenerate` scans active, ready image assets in Site Media and User Media and compares their base derivative variants with the tenant's current image-processing policy.
- The command is read-only by default. Run a dry run first, then pass `--apply` only after reviewing the candidate count.
- Use `--library=site`, `--library=user`, or `--library=all`; `--batch=100` controls the bounded database batch size and `--after-id=N` resumes a library scan from an asset ID.
- Every canonical source is checked for existence, readability, and SHA-256 before regeneration. A failed verification leaves existing derivative records and files untouched.
- New derivatives are written and verified through the existing image-derivative service inside a database transaction. Existing base derivatives are retired only after new generation succeeds; watermark-specific derivatives and historical-version derivatives are not modified.
- The canonical original path, bytes, and checksum are never changed. Old derivative files are deleted only after the replacement records commit. Cleanup failures are logged for later storage reconciliation.
- Each successful rebuild writes an `asset.derivatives_regenerated` audit event. Re-running the command skips assets whose enabled variants, dimensions, MIME type, and stored checksums already match the current policy.
- Animated WebP sources are skipped to avoid flattening animation. Deleted, non-ready, non-image, and policy-disabled assets are not processed.
- This command does not run automatically during deployment and does not modify production until explicitly executed in the target environment.


## Public website image delivery

- Site Media images are delivered to the public website through `GET /api/v1/public/media/{assetId}?variant=medium`. The endpoint resolves the tenant from the registered primary hostname supplied in `X-Site-Domain`; it never accepts a tenant ID or storage path from the browser.
- Public delivery is limited to ready, non-deleted image assets in Site Media that are referenced by at least one published `content_page` through `site_media_usages`. Draft-only, unreferenced, deleted, failed, cross-tenant, and User Media assets return 404.
- Supported variants are `thumbnail`, `thumbnail_list`, `small`, `medium`, `full`, and `webp`. The endpoint serves the ready derivative and falls back to the canonical WebP output only when that canonical output is safe to serve.
- Responses are streamed from the private storage disk. The storage path is never exposed. Responses include an ETag, a short public cache lifetime, `nosniff`, and inline content disposition.
- The Next.js public app proxies the same-origin URL `/media/{assetId}?variant=medium` to Laravel, forwarding the incoming website hostname as `X-Site-Domain`. Use the reusable `PublicMediaImage` component for published content blocks; it renders the same-origin URL and avoids exposing the backend API hostname to the browser.
- The public proxy requires `ARSHIDA_API_BASE_URL` to point to the Laravel API base, for example `https://api.example.test/api`. The incoming host must match the tenant's registered primary hostname.

## Site and Personal Media processing isolation

The media system has two independent libraries: Site Media is the tenant-owned content library, while Personal Media stores assets owned by individual users. Their asset, version, derivative, audit, and base library-settings tables are separate.

Processing policies are also library-scoped:
- `site_media_processing_settings` and its event table govern Site Media.
- `user_media_processing_settings` and its event table govern Personal Media for the tenant.
- The admin processing settings screen selects the library with `?library=site` or `?library=user`. Omitting the parameter preserves the Site Media default for compatibility.
- Upload, image crop, video crop, and derivative regeneration resolve the policy for the selected library. A Personal Media policy change does not alter Site Media behavior.
- Existing Site Media processing configuration is copied into the Personal Media policy once during migration, preserving the previous shared behavior as the starting point. Subsequent changes are independent.

Personal Media remains private storage. A processing-policy split does not grant public delivery or publication rights to user assets. Publication approvals must be scoped to a specific usage/context and must not move an asset into Site Media.
