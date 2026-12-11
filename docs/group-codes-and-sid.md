# Group Codes and SID

**Status:** Approved design baseline for the first group-catalog slice.  
**Implementation boundary:** This catalog selects a starting workspace; it does not replace permissions, responsibility assignments, scope checks, or approvals.

## 1. SID format

The SID is composed in this order:

`{Username}{CreationDate:YYYYMMDD}{GroupCode:4 digits}{Hour:HH}{Minutes:MM}`

Example: `Amir2026100710000203`

- `Amir`: username
- `20261007`: site/user creation date, 7 October 2026
- `1000`: Owner group code
- `02`: hour, 2 a.m.
- `03`: minute 3

On a group change, retain the original creation date, put the new group code in the SID, and use the event hour/minute at the end. The public username/identifier is unique and restricted to ASCII letters and digits only (`A-Z`, `a-z`, `0-9`); it must not contain spaces, underscores, hyphens, or other punctuation.

The SID is strictly internal and must never be returned by any display-oriented API, including APIs used by the Owner or Super Admin. Do not select it into API result sets; internal server-side lookups may use it only when required. The public identifier is `username`, which is unique and contains ASCII letters and digits only. It is not a password, session token, or authorization proof. The backend uses the authenticated user and the stored group code to select the appropriate workspace/API payload; every operation must still pass server-side permission and scope checks. A client-supplied or altered SID never grants access.

## 2. Group-code catalog

Codes start at `1000` and increase in increments of ten. Codes are consecutive in increments of ten; there are no reserved codes in the current catalog.

| Code | Group |
|---:|---|
| `1000` | Owner |
| `1010` | Super Admin |
| `1020` | Sales |
| `1030` | Finance |
| `1040` | Inventory |
| `1050` | Logistics |
| `1060` | Writer |
| `1070` | Senior Writer / Content Manager |
| `1080` | SEO |
| `1090` | Senior Manager |
| `1100` | Executive Manager |
| `1110` | Product and Catalog Manager |
| `1120` | Data Entry |
| `1130` | Customer Support |
| `1140` | Order Manager |
| `1150` | Procurement |
| `1160` | Marketing |
| `1170` | Site and Page Designer |
| `1180` | Developer |
| `1190` | Site Manager |
| `1200` | Human Resources |
| `1210` | Quality Control |
| `1220` | Analyst and Reporting |
| `1230` | Auditor |
| `1240` | Integration Manager |
| `1250` | Student |
| `1260` | Teacher |
| `1270` | Subscriber |
| `1280` | Guest Member |
| `1290` | Class Scheduling and Management |

## 3. Group behavior

- A Writer (`1060`) can create, edit, and approve their own content only within their effective permissions and data scope.
- A Senior Writer / Content Manager (`1070`) can review and approve content across writers within their assigned scope.
- The training-site Class Manager (`1290`) is a separate group for organizing and managing classes.
- Users may have multiple responsibilities. This catalog stores one primary group for initial workspace selection; it does not limit the permission system to one responsibility.
- Owner is group `1000`. Ownership is an immutable invariant: it cannot be transferred, removed, or downgraded through role, permission, API, workflow, or AI actions.
- Each separate site has its own database and its own user/SID namespace. This does not create a shared cross-site administrator.

## 4. User table fields

The users table adds:
- `username`: unique public identifier containing ASCII letters and digits only; this is the identifier shown in the UI and used where a public user identifier is required.
- `sid`: unique internal composite identifier; never expose it through display APIs or UI, even to the Owner or Super Admin.
- `group_code`: primary group code used to choose the initial workspace/API payload.

The migration leaves these fields nullable for legacy records. New Owner bootstrap creates all three. Existing users need a controlled backfill before these fields can be made non-null.

## 5. Security and implementation notes

Group labels and numeric ordering are not permission grants. A code can help select which dashboard or API response to load, but the server must check identity, site-local membership, effective permission, data scope, and approval requirements on every protected operation. Never authorize an action by parsing a client-provided SID.
