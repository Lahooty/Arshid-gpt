# ADR 0009: Immutable Site Owner and Permission-Complete Features

- Status: Accepted
- Date: 2026-10-09

## Context

Arshida requires a single accountable site owner and consistent permission controls for every feature. Role names, levels, wildcard roles, and client-side controls must not create equivalent ownership. Permission checks cannot be postponed until after a feature ships.

## Decision

1. The first user whose successful site-creation transaction creates the account is stored in `accounts.owner_user_id` and is the site's sole Owner.
2. Ordinary application flows cannot change `owner_user_id`, transfer ownership, or create another Owner. Any exceptional recovery design requires a new human-approved ADR and security review.
3. Owner identity is determined only from the active account's `owner_user_id` plus active membership. The real Owner has full control regardless of role-level deny overrides.
4. A role with `role_class=owner` does not make its assignee the Owner. Owner-class roles are excluded from normal role-grant and wildcard permission resolution for non-owners.
5. Every feature must ship permission registry entries, reversible migration, documented defaults/delegation, server-side enforcement, permission-matrix/API contract updates, tests, and documentation in the same implementation slice.
6. Permission definitions use the central `identity_permissions` registry and shared assignment tables. Separate feature permission tables are only created when justified by a distinct domain-owned data model.

## Consequences

- Owner authorization must be checked against account identity, not merely the System Owner role.
- Future role-management use cases must prevent assigning Owner-class privileges as a shortcut to ownership.
- A feature is not complete until its permission entries, enforcement, tests, and documentation are present.
- The existing UI may communicate disabled controls, but server-side checks remain the security boundary.
