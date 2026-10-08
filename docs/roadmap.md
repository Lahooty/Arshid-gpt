# Roadmap

Delivery plan for Arshida. Sequencing follows rules 19–20: validate the architecture with vertical slices before scaling out; V1 is a modular monolith.

## Phase 0 — Foundation

- [x] Repository structure and engineering documentation
- [x] Architecture decisions ADRs 0001–0007
- [x] Laravel 13 modular monolith skeleton
- [x] Docker dev environment
- [x] GitHub Actions CI
- [x] Module boundary enforcement tooling

## Phase 1 — Architectural validation slice

- [x] Identity authorization foundation and PermissionReducer
- [x] Tenant-aware persistence boundaries for the implemented slice
- [x] CI green with architecture/boundary validation

## Phase 1+ — URL, Short Link, SEO, Sitemap and Redirect foundation

- [x] Immutable public URL identity with stable ULID
- [x] SEO slug and canonical URL generation
- [x] Fallback URL to canonical 301 redirect
- [x] Redirect history with conflict protection
- [x] Tenant-scoped short links with collision-safe allocation
- [x] Reusable SEO metadata and indexability foundation
- [x] Canonical/indexable sitemap generation with lastmod
- [x] Sitemap index partitioned by content type
- [x] Automated tests for identity, redirects, short links, sitemap and tenant isolation

Phase 1+ deliberately does not implement CMS, Website Builder, Commerce, CRM, AI, or advanced SEO automation.

## Phase 2A — Site Type & Capability Profiles

- [x] Site type model and capability-profile decision recorded in ADR 0008
- [x] Core content baseline defined for personal/corporate sites
- [x] Commerce/service/education capability boundaries defined
- [x] Education contextual Student/Instructor position-switching model defined
- [x] Commerce measurement pricing, coupons, tax, shipping, payment, order and notification requirements defined
- [ ] Implement profile selection and tenant-scoped persistence
- [ ] Implement capability dependency/provisioning application service
- [ ] Add architecture, unit, feature and tenant-isolation tests
- [ ] Validate Personal, Corporate, Commerce and Education profiles

## Phase 2 — Core operating loop

1. CRM (parties, relationships)
2. Commerce + Payment (orders, checkout, payment intents)
3. Inventory + Logistics (stock, reservations, shipments)
4. Notification + Messaging (templates, dispatch, conversations)

## Phase 3 — Content, Website Builder, Experience, Scheduling, Asset, Document, Search

Content lifecycle, CMS + Website Builder V1, experiential offerings, calendars/bookings, media assets, document generation, and search projections.

## Phase 4 — Intelligence and automation

- [ ] Analytics
- [ ] Business Rules + Workflow
- [ ] Automation
- [ ] AI Copilot

## Phase 5 — Platform scale-out

- [ ] Integration
- [ ] Subscription
- [ ] Public-web read models + Next.js site
- [ ] Production hardening, observability, backup/DR runbooks
