# ADR 0007 — CMS and Website Builder Architectural Boundary

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

CMS and Website Builder are **core Arshida product capabilities**, not optional future features. The original foundation documented a Content context and a Next.js public web, but did not define the page-building capability: composition, structured representation, rendering, and its separation from editorial content.

## Decision

**1. Content ≠ Website Builder.** Content manages editorial/content objects and their lifecycle (creation, versioning, publication). Website Builder owns **page composition and presentation structure**. They are distinct responsibilities with a defined contract between them. ADR 0011 formally classifies Website Builder as an independent bounded context within the canonical 22.

**2. Structured data is the source of truth.** Builder-generated pages are represented as **structured data (JSON)**: pages, sections/blocks/components, page configuration, and reusable components. **Arbitrary generated HTML is NOT the canonical page representation** and is not stored as the primary source of truth.

**3. Rendering flow:**

```
Admin Builder → Page/Component Model → structured page representation
              → API / published read model → Next.js Renderer (public web)
```

- The **backend remains the source of truth** for all builder data.
- **Published/read models** (projections) serve the public web; preview uses the authoritative draft state.
- **Next.js is the public rendering layer** — presentation only, no business logic, no direct database access.
- The model must support **preview vs published state**, **SEO metadata**, **media/assets** integration, **responsive presentation**, and **website templates / theme configuration**.

**4. Evolution path (documented, not committed to schedule):**

- **V1:** block-based editor.
- **V2:** drag & drop + responsive controls.
- **V3:** developer mode / custom components / SDK / marketplace.

**5. No implementation yet.** This ADR fixes the architectural boundary and responsibilities only; implementation is scheduled via `docs/roadmap.md` and remains vertical-slice driven.

## Consequences

- Builder data is queryable, portable, themeable, and safe to evolve — never a blob of HTML.
- Public rendering is replaceable (Next.js) without touching page models.
- Preview/published duality must be designed into the Website Builder read-model contracts from the first implementation slice.
