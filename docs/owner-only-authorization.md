# Owner-only Authorization and Permission Levels

Status: backend enforcement and permission-management API implemented; the admin UI is not present yet.

## 1. Security objective

A site's Owner is the authoritative principal for owner-only operations. Customers, students, operators, managers, administrators, custom roles, groups, and AI agents do not receive owner-only capabilities by default. A non-owner may receive a specific owner-only capability only through an explicit, per-user grant performed by that site's Owner.

The owner-only permission is not an ordinary role permission. It must not be inherited from a role, group, role level, wildcard role, or `grants_all_permissions`.

## 2. Owner detection

- The authenticated user is resolved through an active `identity_memberships` record to the current site's `tenant_id`.
- The authoritative Owner is the user referenced by `accounts.owner_user_id` for that same `tenant_id` and an active account.
- A role name, role class, numeric level, client-provided ID, request payload, or UI state is never proof of ownership.
- A missing account, inactive membership, or mismatch fails closed.
- A user cannot use an owner grant from another site; all membership and assignment reads are scoped to the current tenant.

## 3. Role hierarchy and ordinary permissions

The authorization model supports role classes such as Owner, Admin, Manager, Operator, Viewer, and Custom, plus role levels, group membership, explicit role grants/denials, and per-user overrides.

For ordinary permissions, explicit user overrides and role decisions are reduced by the existing permission reducer; denial wins across conflicting role grants. Tenant membership is required before any decision.

For permissions registered in `OwnerOnlyPermission`, the rule is stricter:
1. The site's Owner is allowed.
2. A non-owner is allowed only when an explicit per-user `ALLOW` override exists for that exact permission and tenant.
3. Role grants, group inheritance, role level, and `grants_all_permissions` are ignored.
4. No grant is the same as denied.

## 4. Protected capability: change site type

Permission key: `settings.site.type.change`.

The capability gates changing the site type, including switching to Commerce and switching away from Commerce. The caller must also satisfy the route's ordinary `settings.site.update` permission.

- Moving to Commerce requires the existing `confirm_site_type_change=true` acknowledgement and returns a 409 warning if it is missing.
- Moving away from Commerce requires `confirm_irreversible_deletion=true` and returns a 409 irreversible-data warning if it is missing.
- A confirmation flag is not authorization; authorization is checked server-side before evaluating the warning.
- **Important limitation:** the catalog deletion operation itself is not yet implemented because the commerce product/category/tag persistence layer is not yet available. The current confirmed downgrade changes the site type but does not actually purge catalog records. Do not describe this as completed destructive cleanup; implement the catalog deletion service and tests before production use.

## 5. Owner-only permission management API

Authenticated routes:

- `GET /api/v1/identity/permissions/owner-only/{userId}`: returns the current state for an active member of the same site, including `enabled`, `can_manage`, and `control_state`.
- `PUT /api/v1/identity/permissions/owner-only/{userId}` with `{"enabled": true|false}`: grant or revoke the exact capability for a same-site member.

Only the account Owner may call the write operation. Non-owner write attempts return 403. The Owner cannot grant permissions across sites or create a delegated grant for the Owner account itself. Granting a capability creates a per-user override, never a role or group grant.

The permission key is registered by a migration. If it is absent, the API fails closed with 503 rather than silently allowing the operation.

## 6. Admin UI contract

The React admin UI must render this capability in the permission table for all roles and user types, but only Owner can edit it.

- Owner view: checkbox/toggle is enabled; Owner can grant or revoke the permission for an eligible member.
- Non-owner admin/manager view: control is visibly disabled/greyed out and read-only. The API response's `control_state=disabled` and `can_manage=false` are the UI contract.
- Customers, students, and other users do not get the capability by default.
- A disabled control is a usability hint only; the server-side 403 check is the security boundary.
- The UI must not represent a request as successful until the API confirms it.

The admin frontend is not yet implemented in this repository; therefore, the greyed-out visual state is specified but not yet rendered.

## 7. Required security tests

- Owner is allowed without an override.
- An administrator with a wildcard/all-permissions role is denied by default.
- Role or group grants cannot grant this capability.
- An explicit Owner-created per-user grant allows the delegated member.
- Revocation removes the delegated capability.
- Non-owner grant/revoke attempts return 403.
- Cross-site and inactive memberships fail closed.
- Changing site type is denied without the protected permission, even if the caller has ordinary site-settings permission.
- Missing confirmation produces a warning and leaves the current site type unchanged.
- Catalog deletion must be atomic, tenant/site scoped, audited, and tested before it can be described as implemented.

## 8. Future audit requirement

The permission API currently stores the effective grant but does not yet append a dedicated immutable audit event. Before production, record grant/revoke actor, target user, site, permission key, timestamp, request ID, and outcome in an append-only audit log.


## 9. Immutable, unique Owner

The first user whose successful site-creation transaction creates the `accounts` record is the sole Owner. `accounts.owner_user_id` is authoritative and must not be changed by any ordinary product workflow. There is no Owner transfer, no second Owner, and no promotion-to-Owner operation. If account recovery ever becomes necessary, it requires a separate human-approved ADR and security review rather than a role or permission change.

The real Owner has full control over the account's permission system, even when a role-level deny override exists. This is an account invariant, not a consequence of the `System Owner` role. A user with `role_class=owner` is not the Owner unless that user's ID matches `accounts.owner_user_id`; Owner-class roles must not grant permissions or wildcard access to non-owners. The server checks the active membership and account record on each authorization decision.

## 10. Permission-complete feature requirement

Every feature implementation must include, in the same slice:

1. Stable permission keys and resource/action metadata.
2. A reversible Laravel migration registering the permission entries in `identity_permissions`.
3. Documented default grants, role behavior, and explicit per-user delegation rules.
4. Server-side enforcement for every protected read and mutation.
5. Updated permission-matrix/API contract.
6. Unit and feature tests for allowed, denied, Owner, and cross-tenant cases.
7. Documentation updated with the feature.

The shared `identity_permissions` registry and assignment tables are the default. A separate SQL permission table per feature is not required; create feature-owned tables only when they represent actual domain data. UI-only hiding or disabling is never authorization.
