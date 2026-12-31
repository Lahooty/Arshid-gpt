# Single-Site Type & Capability Profiles

## Product model

Arshida V1 manages one website per installation and one independent database. This model configures that single website; it is not a multi-site CMS and does not provide a site registry or multi-site administration. There is no tenant or membership layer. The common website foundation is separated from specialized capabilities.

Site Type -> Capability Profile -> Enabled/Provisioned Capabilities

## Site profiles

| Site type | Core content | Specialized capabilities |
|---|---|---|
| Personal | Pages, Blog Categories, Blog Tags, Posts | None by default |
| Corporate | Pages, Blog Categories, Blog Tags, Posts | None by default |
| Commerce | Core content | Commerce |
| Service | Core content | Service |
| Education | Core content | Education |
| News | Core content, editorial publishing | News |
| Any eligible profile | Existing capabilities | Reservation when explicitly enabled |

## Commerce capability

Commerce is composed of independently testable concerns:
- Catalog and categories
- Products
- Measurement/pricing rules
- Coupons
- Tax
- Shipping/transfer
- Payment gateway integration
- Payment verification
- Order lifecycle
- Customer order management
- Transactional notifications

### Measurement pricing

A product may define a measurement basis and calculation rule. Supported measurement families include SI-compatible length, volume, mass/weight, dimensions, perimeter, area, external surface area, and distance.

The calculation pipeline is:
measurement -> normalized unit -> formula -> unit/base price -> quantity -> discounts -> tax -> shipping -> final total

Minimum quantities and coupon rules are first-class inputs.

## Education capability

Education introduces contextual positions rather than permanent user types.

Person -> Position -> Context

A person can be Instructor in one class/context and Student in another class/context.

Position switching must be explicit and must load the permissions and available operations for the active position. It must not require duplicate accounts.

## Site type and eligible user groups

The selected site type controls which operational group codes may be newly assigned. Group codes are workspace/catalog labels only and never grant permissions by themselves. Owner (1000) and Super Admin (1010) remain governed by their separate protected authority workflows.

| Site type | Additional eligible groups | 
|---|---|
| Personal | None beyond common groups |
| Corporate | None beyond common groups |
| Commerce | Sales 1020, Finance 1030, Inventory 1040, Logistics 1050, Product/Catalog Manager 1110, Order Manager 1140, Procurement 1150 |
| Service | Sales 1020, Finance 1030 |
| Education | Finance 1030, Student 1250, Teacher 1260, Class Scheduling and Management 1290 |

Common groups available for all six site types: 1060, 1070, 1080, 1090, 1100, 1120, 1130, 1160, 1170, 1180, 1190, 1200, 1210, 1220, 1230, 1240, 1270, 1280, 1300.

### Group 1300 — General Site Member

1300 is the common, low-privilege General Site Member group for ordinary registered members across all six site types. It is not reserved for downgrade events and is not an authorization grant. Actual permissions must be decided by authorization policies and explicit assignments. Its global catalog definition must remain available; migration changes only affected assignments.

News uses common editorial roles; it has no extra specialized group codes at this stage. The six site types have 30 directed migration paths: each type can migrate to each of the other five types; same-type changes are not migrations. Every path must be evaluated against source and destination capabilities, and upgrades and downgrades are not assumed to be symmetric.

The application rejects assigning a specialized group that is not eligible for the current site type. When no site profile exists yet, the compatibility check is skipped for legacy/bootstrap compatibility.

### Site-type migration and recovery

Every change between two existing site profiles is represented by a durable migration record and uses the same queued reconciliation workflow; the 30 directed transitions are not split between synchronous upgrades and asynchronous downgrades.

- When a transition removes any capability from the source profile, only the actual Owner may approve it. The request requires `confirm_group_migration` and any capability-specific warning confirmation. The operation does not silently delete data owned by the removed capability.
- When a transition adds capabilities or changes between profiles without removing capabilities, the actual Owner or a member with `settings.site.update` plus an explicit delegation for `settings.site.type.change` may request it; capability-specific warnings still require confirmation. These transitions are also queued so target group compatibility is checked consistently.
- A site-type change must be submitted separately from localization changes. While a migration is running or failed, the site is blocked with HTTP 503; only the Owner's migration-status and retry endpoints remain available.
- The worker processes membership records in batches of up to 200, including active and inactive memberships. It records a user-ID checkpoint, verifies the processed/total membership counts and target group compatibility, and only then saves the destination profile.
- If a member's primary group is incompatible with the destination, the member is moved to Site Manager (1190) only under the approved downgrade management-group rule; otherwise the fallback is General Site Member (1300). Owner (1000) and Super Admin (1010) are never rewritten. For members whose primary group changes, site-specific group-role links are removed, active/pending responsibility assignments are revoked, direct permission overrides are removed, and the SID is regenerated. Compatible group assignments and their permissions are retained.
- A failed migration keeps the site blocked. Retry is Owner-only, atomically claims the failed record, restores the active lock, and resumes from the last committed checkpoint. Re-running a completed job is a no-op. The target profile is not exposed until the reconciliation succeeds.

**Single-site architecture:** Each account/deployment configures exactly one website. Migration reconciles direct user, role, responsibility and permission state within this installation. It does not model or migrate memberships across websites; separate websites use separate installations and databases.

Migration acceptance requires all 30 directed paths to complete under automated tests, active/suspended user coverage, target group compatibility, role-link/responsibility/override reconciliation when a group changes, SID invariants, idempotent completion, duplicate prevention, and checkpoint recovery. Business-data migration is not claimed for product/order/learning handlers that do not yet exist; those capabilities remain subject to the separate site-type capability acceptance matrix. A queue worker must be running for migrations to complete.

## Provisioning rules

1. The single site's profile provisions only its declared capabilities and dependencies.
2. Optional capabilities are not installed merely because another profile uses them.
3. Enabling a capability later is an explicit application operation.
4. Capability dependencies are declared, validated, and tested.
5. Removing a capability cannot silently destroy its owned data.
6. Cross-context access uses public application contracts and domain events only.
7. Internal tenant/account isolation applies to all tenant-owned capability configuration; it must not be used to introduce multiple website records under one account.

## Implementation order

1. Define profile/capability contracts and dependency rules.
2. Implement profile selection and persistence.
3. Implement provisioning/enablement application service.
4. Add architecture and feature tests.
5. Validate with Personal, Corporate, Commerce, and Education fixtures.
6. Only then expand the specialized vertical slices.

## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
