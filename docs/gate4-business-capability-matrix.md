# Gate 4 — Business Capability Acceptance Matrix

**Status:** OPEN — first persisted CMS page-management slice implemented; full business verticals remain unaccepted.
**Repository:** `Lahooty/Arshid-gpt`, branch `backend`
**Checked:** 2026-10-09
**Rule:** A capability is delivered only when a real persisted application path exists, server-side authorization is enforced, and positive/negative tests cover the user journey. Permission keys, capability-profile declarations, domain requirements, and documentation alone do not count.

## Evidence-backed current baseline

The API registry exposes identity/settings/URL foundations plus the first persisted structured-page management slice. This slice has tenant-scoped persistence, central permission keys, server-side permission middleware, site-capability gating, and feature tests. It does not yet include public Next.js rendering, editorial review/scheduling, media lifecycle, categories/tags, or a complete Website Builder.

| Capability / flow | Current evidence | Gate 4 classification |
|---|---|---|
| Account, membership, groups, responsibilities, authorization | Identity controllers/services and security/lifecycle feature tests | Implemented foundation; not a business vertical |
| Site profile and capability selection | `SelectSiteType`, site profile persistence and migration tests | Implemented configuration; does not deliver specialized business operations |
| Site identity, domain, SEO metadata, sitemap, URL patterns, redirects, short links | Settings and URL controllers/services with feature tests | Implemented platform foundation |
| Business profile | `BusinessProfileController`, persistence service, API and persistence tests | Implemented profile data only; not CRM or commerce |
| Structured CMS page management (admin API) | `ContentPageController`, `ContentPage` aggregate, tenant-scoped repository, migration, central permissions, positive/negative/cross-account feature tests | FIRST SLICE IMPLEMENTED — public rendering and full CMS/Builder lifecycle remain open |
| Posts/categories/tags, editorial workflow, public Next.js rendering and full structured Website Builder | Not yet evidenced by handlers/rendering | NOT IMPLEMENTED |
| Commerce catalog, products, pricing, carts, checkout, orders, coupons, tax, shipping, customer order lifecycle | No corresponding business CRUD routes/handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Payment intents, gateway integration, payment verification/reconciliation | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| CRM parties, customer records, relationships, leads | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Inventory, stock movements, reservations, procurement | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Logistics, shipment preparation/dispatch/delivery | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Service offerings, service-specific booking/work execution | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Education courses, class scheduling/management, enrollment, attendance, assignments | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| News editorial workflow, review, scheduling and publication | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |
| Media asset lifecycle, document generation, notification dispatch, search, analytics, workflow and AI operations | No corresponding business handlers in current `routes/api.php` | NOT IMPLEMENTED |

## Six site-type acceptance matrix

The common identity/settings/URL foundation is not equivalent to acceptance of the site type's business use case.

| Site type | V1 business vertical that must be verified | Current status |
|---|---|---|
| Personal | Structured pages, blog posts/categories/tags, public rendering and lifecycle | PARTIAL — structured page admin CRUD; blog and public rendering open |
| Corporate | Structured pages, blog posts/categories/tags, public rendering and lifecycle | PARTIAL — structured page admin CRUD; blog and public rendering open |
| Commerce | Catalog/categories/products, pricing, cart/order lifecycle, checkout/payment boundary | OPEN — business profile alone is not commerce |
| Service | Service catalogue, inquiry/booking or explicitly agreed service workflow | OPEN — service handlers not evidenced |
| Education | Courses/classes, scheduling, enrollments, attendance and contextual student/instructor permissions | OPEN — education handlers not evidenced |
| News | Editorial content, review/approval, publication/scheduling and public delivery | OPEN — editorial handlers not evidenced |

## First delivered slice: structured page management

- Admin API: list, read, create, update, delete pages.
- Source of truth is JSON structured blocks (`type` + `data`), not arbitrary HTML.
- Page slugs are URL-safe and unique within the account; lifecycle status is draft/published.
- Account context is derived from authenticated membership; repository queries are tenant-scoped.
- Registered permissions: `content.pages.view`, `content.pages.create`, `content.pages.update`, `content.pages.delete`. Registration does not implicitly grant access; Owner bypass follows the immutable account-owner invariant, and non-owners require normal explicit authorization grants.
- Access is rejected if the site profile does not enable `pages`.
- Not yet included: public Next.js rendering, publication delivery, media integration, categories/tags/posts, scheduling/review, and frontend Website Builder UI.

## Acceptance checklist per vertical

- [ ] Scope and exclusions are approved for the vertical and site type.
- [ ] Real application handlers and domain-owned persistence exist; no permission-key-only claims.
- [ ] Account/site context is derived server-side; cross-account access is denied.
- [ ] Permission registry, enforcement, delegation/Owner rules and audit events are implemented.
- [ ] Positive, validation, unauthorized, cross-account, lifecycle and failure/retry tests pass.
- [ ] Capability is unavailable when the selected profile does not enable it.
- [ ] API behavior is documented and can be exercised end-to-end.
- [ ] CI passes on the exact implementation commit.

## Recommended implementation order

Follow the roadmap's core operating loop, but validate one end-to-end vertical before scaffolding every domain: (1) Commerce catalog/product slice, (2) CRM customer/party slice, (3) order/checkout/payment boundary, (4) inventory, (5) logistics, (6) content/CMS and each specialized Service/Education/News slice. CMS and Website Builder remain core product capabilities and must not be treated as optional add-ons. The sequence is a recommendation only; it does not change the approved V1 scope.

## Boundary

This audit is based on registered API routes and inspected implementation/tests. The structured-page admin API is a first slice, not acceptance of CMS as a whole. Gates 1–3 remain closed for their documented existing scope. Gate 4 stays open until the agreed V1 business capabilities are implemented or explicitly excluded.
