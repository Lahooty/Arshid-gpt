# Single-Site Type & Capability Profiles

## Product model

Arshida V1 manages one website per deployment/account. This model configures that single website; it is not a multi-site CMS and does not provide a site registry or multi-site administration. The common website foundation is separated from specialized capabilities.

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

### Owner-approved downgrade reconciliation

A downgrade that removes capabilities is a separate Owner-only operation and requires explicit confirmation (`confirm_group_migration`) plus any capability-specific destructive-data confirmation. It creates a durable migration record and runs on the queue in batches of 200 active memberships. The site is globally blocked with HTTP 503 while the migration is running or failed; only the Owner migration-status and retry endpoints remain available. The selected site profile is not changed until every batch succeeds. On failure, the site stays blocked and the Owner must retry; the job resumes from its last committed user ID.

**Single-site architecture:** Each account/deployment configures exactly one website. Migration reconciles that site's memberships and updates the user's primary group/SID as required; it does not model or migrate a user's memberships across multiple sites. `tenant_id` is an account-isolation key in the current persistence layer, not a product feature for creating multiple websites under one account.

Migration acceptance requires all membership states to be accounted for; target group compatibility; review/revocation of role links, responsibilities, direct permission overrides, and security identifiers according to approved policy; zero incompatible assignments; verified handling of removed-capability data; and a recoverable failure state. `completed` is valid only after all checks pass.

Members whose primary group is no longer eligible move to Site Manager (1190) only when their previous primary group is one of the recognized management groups (1090, 1100, 1190, 1200); all other affected members move to General Site Member (1300). Owner (1000) and Super Admin (1010) are never rewritten. For each migrated member, site-specific group-role links are removed, active/pending responsibility assignments are revoked, direct permission overrides are removed, and the SID is regenerated. These security changes require explicit Owner confirmation. The global group catalog remains intact for other site types. A queue worker must be running for the migration to complete.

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