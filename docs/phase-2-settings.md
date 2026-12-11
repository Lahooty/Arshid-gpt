# Phase 2 — Global Settings, Time, Location and Calendar Foundation

Phase 2 establishes the installation-local temporal and localization foundation required before CMS lifecycle and scheduled publishing.

## Scope

- Installation timezone with IANA validation.
- UTC as canonical time.
- User timezone/presentation overrides.
- Gregorian and Persian (Jalali) calendars.
- Locale, date/time format and 12/24-hour clock.
- First day of week, business hours and closed days.
- Installation holidays and recurring holiday flag.
- Operational locations, coordinates and location timezone.
- Default shipping location.
- Scheduled timestamp normalization to UTC.

## Rules

1. Persist instants in UTC; calendar choice changes presentation/input only.
2. IANA timezone identifiers provide timezone and DST rules.
3. Installation settings are defaults; user settings may override presentation.
4. Installation-owned records belong directly to this installation; no tenant_id or tenant-scoped query is used.
5. Lifecycle scheduling consumes UTC instants.
6. Location timezone must not silently change tenant timezone.
7. No CMS, Builder, Commerce, Workflow or AI behavior belongs here.

## Exit criteria

Migrations, domain validation, UTC normalization, Persian/Gregorian conversion and automated tests must pass; CI must be fully GREEN before Phase 2 is declared complete.
