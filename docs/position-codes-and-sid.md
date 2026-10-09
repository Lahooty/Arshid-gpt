# Position Codes and SID

**Status:** Approved design baseline for the first position-catalog slice.  
**Implementation boundary:** This catalog selects a starting workspace; it does not replace permissions, responsibility assignments, scope checks, or approvals.

## 1. SID format

The SID is composed in this order:

`{Username}{CreationDate:YYYYMMDD}{PositionCode:4 digits}{Hour:HH}{Minutes:MM}`

Example: `Amir2026100710000203`

- `Amir`: username
- `20261007`: site/user creation date, 7 October 2026
- `1000`: Owner position code
- `02`: hour, 2 a.m.
- `03`: minute 3

On a position change, retain the original creation date, put the new position code in the SID, and use the event hour/minute at the end. The username component is restricted to ASCII letters, digits, underscores, and hyphens so the concatenated fields remain valid.

The SID is internal and is not returned by the ordinary user API. It is not a password, session token, or authorization proof. The backend uses the authenticated user and the stored position code to select the appropriate workspace/API payload; every operation must still pass server-side permission and scope checks. A client-supplied or altered SID never grants access.

## 2. Position-code catalog

Codes start at `1000` and increase in increments of ten. Code `1170` remains reserved because Senior Writer and Content Manager are one position, not two.

| Code | Position |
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
| `1180` | Site and Page Designer |
| `1190` | Developer |
| `1200` | Site Manager |
| `1210` | Human Resources |
| `1220` | Quality Control |
| `1230` | Analyst and Reporting |
| `1240` | Auditor |
| `1250` | Integration Manager |
| `1260` | Student |
| `1270` | Teacher |
| `1280` | Subscriber |
| `1290` | Guest Member |
| `1300` | Class Scheduling and Management |

## 3. Position behavior

- A Writer (`1060`) can create, edit, and approve their own content only within their effective permissions and data scope.
- A Senior Writer / Content Manager (`1070`) can review and approve content across writers within their assigned scope.
- The training-site Class Manager (`1300`) is a separate position for organizing and managing classes.
- Users may have multiple responsibilities. This catalog stores one primary position for initial workspace selection; it does not limit the permission system to one responsibility.
- Owner is position `1000`. Ownership is an immutable invariant: it cannot be transferred, removed, or downgraded through role, permission, API, workflow, or AI actions.
- Each separate site has its own database and its own user/SID namespace. This does not create a shared cross-site administrator.

## 4. User table fields

The users table adds:
- `username`: unique login/display identifier used in SID generation.
- `sid`: unique internal composite identifier; hidden from normal user serialization.
- `position_code`: primary position code used to choose the initial workspace/API payload.

The migration leaves these fields nullable for legacy records. New Owner bootstrap creates all three. Existing users need a controlled backfill before these fields can be made non-null.

## 5. Security and implementation notes

Position labels and numeric ordering are not permission grants. A code can help select which dashboard or API response to load, but the server must check identity, site-local membership, effective permission, data scope, and approval requirements on every protected operation. Never authorize an action by parsing a client-provided SID.
