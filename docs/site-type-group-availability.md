# Site-Type Group Availability

This table mirrors `SiteTypeGroupPolicy`. Availability selects which operational workspace groups can be used for a site's type; it does not grant permissions. Group codes alone never authorize an operation. Owner (1000) and Super Admin (1010) are protected authority profiles and are managed separately.

Common groups available to all six site types:
`1060, 1070, 1080, 1090, 1100, 1120, 1130, 1160, 1170, 1180, 1190, 1200, 1210, 1220, 1230, 1240, 1270, 1280, 1300`.

| Site type | Additional groups |
|---|---|
| Personal | None |
| Corporate | None |
| Commerce | 1020 Sales, 1030 Finance, 1040 Inventory, 1050 Logistics, 1110 Product/Catalog, 1140 Order Manager, 1150 Procurement |
| Service | 1020 Sales, 1030 Finance |
| Education | 1030 Finance, 1250 Student, 1260 Teacher, 1290 Class Scheduling and Management |
| News | None |

## Permission profile rule

- The site-type policy controls availability, not access rights.
- Responsibility templates define task-specific grants. If multiple templates share a group code, do not union their grants into an unconditional group-wide grant.
- Group 1300 (General Site Member) is available on all six site types and has a minimal built-in template for `account.profile.view` and `orders.own.view`.
- `orders.own.view` must be enforced against the persisted order owner and current account. It must be denied when the site has no order capability. The presence of this key in a template is not sufficient security.
- Each resource-specific handler must load the resource from the current account's persisted data and derive authorization context server-side. Never trust client-provided ownership, account ID, amount, discount, status, or assignment fields.
- Owner (1000) derives from `accounts.owner_user_id`. Super Admin (1010) derives from the active Owner-approved `identity_super_admins` record. Neither authority is inferred from the numeric group code.

## Implementation status

The availability map and group-1300 template are implemented. End-to-end context checks for every business handler remain a separate required task; do not claim complete authorization until those handlers have negative tests and CI passes.


## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
