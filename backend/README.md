<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is the web application framework used as the backend foundation for Arshida.

## Phase 3 — Identity, Users & Access

The backend is being aligned to a single-installation model: each installation manages one website in one independent database. Authorization is resolved from users, roles, permissions, and the installation's immutable Owner.

- Person is the stable human identity; User is the authenticated account.
- A User can be linked to one Person through person_id.
- Users belong directly to the one installation; no tenant membership or site switching is used.
- Roles are classified as Owner, Admin, Manager, Operator, Viewer, or Custom.
- The first installed user is bootstrapped as the System Owner.
- Role permissions are evaluated with explicit user overrides.
- Owner access is broad by role classification, while an explicit user deny still wins.
- AI agents do not receive implicit Owner or superuser access.

## Agentic Development

Repository architecture and CI checks are required before merging changes.

## Contributing

Changes must preserve the modular-monolith boundaries and pass CI.

## License

The project remains licensed under the MIT license.

## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.

Backend architecture audit stages 1, 2, and 3 are complete. The Stage 3 handover documents the integration contracts, transaction and repository boundaries, verification results, and remaining staging/release checks.

## Controlled real-world testing

See [the staging and real-world testing handover](docs/real-world-testing-handover.md) for the verified backend baseline, infrastructure requirements, deployment sequence, test matrix, stop conditions, and remaining release boundaries.
