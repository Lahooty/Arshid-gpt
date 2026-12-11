# Standards & Specifications

## 1. Purpose

Arshida uses recognized international standards and established web/security specifications wherever they provide a stable contract for interoperability, localization, data integrity, accessibility, SEO, or security.

This document is the project registry for standards. A standard listed here is not automatically considered fully implemented.

Each entry has one of these statuses:

- Implemented — the current codebase uses the standard in a verified implementation.
- Adopted — the architecture requires the standard for the relevant capability, but implementation may be incomplete.
- Planned — reserved for a later implementation phase.
- Conditional — applies only when the related feature is enabled.

Rule: project-specific behavior must not silently redefine an external standard. Any intentional deviation requires an ADR.

## 2. Standards Registry

| Standard / Specification | Scope in Arshida | Status |
|---|---|---|
| ISO 3166-1 | Country identity and ISO alpha-2 country codes | Implemented |
| ISO 3166-2 | Administrative subdivision / Region codes | Adopted / Data foundation implemented |
| ISO 4217 | Currency codes | Adopted |
| ISO 8601 | Date/time representation and interchange | Adopted |
| RFC 3339 | API date/time representation where applicable | Adopted |
| IANA TZDB | Time-zone identifiers and timezone data | Adopted |
| BCP 47 | Locale and language tags | Adopted |
| Unicode / UTF-8 | Text and character encoding | Adopted |
| Unicode CLDR | Localization data, locale-sensitive formatting and calendar data | Adopted |
| JSON | Structured API/page/configuration data | Adopted |
| HTTP Semantics | Web/API request and response behavior | Adopted |
| HTTPS / TLS | Transport security | Adopted |
| OpenAPI | API contract/documentation | Planned |
| WCAG 2.2 | Accessibility of Admin and Public Web interfaces | Adopted |
| OWASP ASVS | Application security verification baseline | Adopted |
| OWASP Top 10 | Web application security risk baseline | Adopted |
| Schema.org | Structured data for Public Web / SEO | Planned |
| XML Sitemap protocol | Search-engine discoverability | Adopted |
| robots.txt standard | Crawler access policy | Adopted |
| Canonical URL conventions | Duplicate URL control and SEO | Adopted |
| PCI DSS | Payment-card data security | Conditional |
| ISO 639 / BCP 47 language identifiers | Language/locale modeling | Adopted |

## 3. Identity and Geography

### 3.1 Countries

The canonical country identity is based on ISO 3166-1 alpha-2.

Rules:

- Country codes are stored as uppercase two-letter codes.
- The supported country catalog must not contain Regions or dependent territories as countries.
- The current Arshida country catalog contains 195 supported countries.
- Country is a business/geographic identity and must not automatically override user localization preferences.

### 3.2 Regions

Administrative subdivisions use ISO 3166-2 as the external reference model.

Arshida models a Region separately from Country:

- Country = primary political/legal country entity.
- Region = administrative subdivision associated with a country.
- Dependent Territory = separately modeled territory administered by a country.

A Region code is scoped by its country. Where applicable, the full ISO subdivision identifier is derived as:

COUNTRY_ALPHA2-SUBDIVISION_CODE

The local subdivision code must never be interpreted as globally unique without its country.

### 3.3 Geographic entity types

Arshida keeps these concepts explicitly separate:

- country
- region
- dependent_territory

This prevents geographic regions or dependent territories from contaminating the canonical 195-country catalog.

## 4. Localization

Localization follows standards-based identifiers rather than hard-coded country assumptions.

### Time zones

Use IANA TZDB identifiers.

Example: Asia/Tehran

### Locale and language

Use BCP 47 language tags and Unicode/CLDR data for locale-sensitive behavior.

Examples:

- fa-IR
- en-US

### Date and time

Use ISO 8601 for interchange and RFC 3339 for API representations where RFC 3339 is the selected HTTP/API profile.

The user's calendar, locale, timezone and clock preferences are independent settings. Country provides defaults/recommendations only.

### Text encoding

UTF-8 is the required application text encoding.

## 5. Currency and Measurement

### Currency

Currency identity must use ISO 4217 codes.

Examples:

- IRR
- USD
- EUR

Country selection must not permanently force the currency. A business may operate in a country while using another currency.

### Measurement

Measurement units are modeled independently from country.

The measurement architecture supports:

- dimensions
- units
- conversion factors
- country/system defaults
- tenant overrides
- product-specific sales/inventory conversions
- derived measurement formulas

Country may provide an initial recommendation; it must not overwrite an explicitly customized measurement profile.

Derived sales bases such as area, volume and perimeter are modeled as formulas/concepts, not incorrectly introduced as physical base units.

## 6. API and Data Interchange

### JSON

JSON is the default structured interchange format for API payloads and structured configuration/page data where JSON is appropriate.

### API field naming

Arshida API fields use snake_case.

### HTTP

HTTP semantics are followed for methods, status codes, headers, caching and request/response behavior.

### OpenAPI

Public API contracts should be documented with OpenAPI once the API surface is sufficiently established.

## 7. Web, SEO and Public Web

The Public Web layer follows established web conventions for:

- canonical URLs
- XML sitemaps
- robots.txt
- structured metadata
- Schema.org structured data
- stable HTTP semantics

SEO behavior must not become coupled to internal database implementation details.

## 8. Accessibility

WCAG 2.2 is the accessibility baseline for user-facing Admin and Public Web interfaces.

Accessibility requirements should be considered during component and page-builder design rather than added only as a final audit.

## 9. Security

OWASP ASVS is the application-security verification baseline.

OWASP Top 10 is used as a risk-awareness baseline, but it does not replace ASVS requirements.

Additional project security rules are defined in:

- docs/security.md
- IMPLEMENTATION_PROTOCOL.md
- relevant ADRs

Transport security uses HTTPS/TLS in deployed environments.

## 10. Payment Security

PCI DSS is conditional.

Arshida must not claim PCI DSS compliance merely because a payment integration exists. If Arshida stores, processes, transmits, or otherwise handles payment-card data, the exact integration boundary and applicable PCI DSS responsibilities must be documented before implementation.

Prefer hosted/tokenized payment flows that minimize Arshida's card-data exposure.

## 11. Standard Governance

When adding a new external standard:

1. Identify the exact standard/specification and version where relevant.
2. Define the Arshida scope.
3. Mark the implementation status.
4. Add tests/validation where the standard creates machine-verifiable requirements.
5. Update this registry.
6. Add an ADR when the choice affects architecture or creates a meaningful trade-off.

When a standard changes:

1. Do not silently change persisted semantics.
2. Check backward compatibility.
3. Update the registry and affected ADRs.
4. Add migration/versioning notes when required.
5. Keep old data readable unless an explicit migration strategy exists.

## 12. Source-of-Truth Rule

External standards define interoperability contracts; Arshida domain models define business behavior.

Therefore:

- ISO does not become the Arshida domain model.
- External codes may be stored as standardized identifiers.
- Business rules remain inside the relevant bounded context.
- Imported external data must be validated before entering the domain.
- A third-party dataset must not be described as the official standard itself.

## 13. Implementation Status Rule

The registry must remain honest.

Do not mark a standard Implemented merely because:

- a dependency exists,
- a document mentions the standard,
- a code comment references it, or
- a future design intends to use it.

Implementation status requires evidence in code, tests, configuration, or another verifiable project artifact.
