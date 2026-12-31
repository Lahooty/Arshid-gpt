# Git reconciliation — 2027 first round

Date: 2027-01-01  
Repository: `Lahooty/Arshid-gpt`  
Source branch: `backend`  
Working branch: `round-1-2027`

## Snapshot comparison

The supplied ZIP contains 569 files; the Git tree at the inspected backend head contains 571 blobs. Backend application file counts match, but eight legacy `Tenant*` persistence models are replaced by eight installation/site persistence models in the ZIP. The ZIP contains two additional database migrations for activity-log and content tenant-scope removal. The ZIP has 111 backend test files while Git has 115.

## Important preservation decision

Four migration safety tests exist in Git but are absent from the ZIP:
- AutomationSingleInstallationMigrationSafetyTest
- AutomationSingleInstallationMigrationTest
- SingleInstallationMediaMigrationSafetyTest
- SingleInstallationSettingsMigrationSafetyTest

They are intentionally preserved. They cover collision handling and row preservation and must not be deleted during reconciliation.

## Changes included in this preparation commit

- Replace the eight obsolete Tenant* settings persistence models with installation/site model records.
- Add migrations to remove tenant scope from identity activity logs and content records, preserving data and replacing indexes.
- Update the identity responsibility authority source to `identity_site_owner.user_id`.
- Add the single-installation architecture contract and add current-architecture notices to key project, backend, security, API, and ADR documentation.

## Not release-ready

The old branch test files that assume tenant-scoped rows still need reconciliation with the ZIP's single-installation behavior. The four migration safety tests are preserved. Full PHPUnit, PHPStan, and real database migration runs are not possible from this preparation commit because dependencies and a representative database are not available in this environment. This branch is a review/preparation branch, not a release approval.
