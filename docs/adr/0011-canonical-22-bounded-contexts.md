# ADR 0011 — Canonical 22 Bounded Contexts and Platform Infrastructure

- **Status:** Accepted
- **Date:** 2026-11-06
- **Deciders:** Product Owner

## Context

The repository's architecture documents disagree on whether Arshida has 22 or 23 bounded contexts. The canonical list in `MASTER_CONTEXT.md` contains 22 entries, but it places Platform in that list while the domain model separately numbers Website Builder as context 23. The modular architecture ADR also describes 23 contexts. This creates ambiguity about context ownership, module boundaries, and implementation sequencing.

ADR 0007 already establishes that Content and Website Builder have distinct domain responsibilities. The architecture therefore needs to recognize Website Builder as an independent bounded context without increasing the approved total beyond 22.

## Decision

1. Arshida has **exactly 22 bounded contexts**. The canonical numbered list is maintained only in `MASTER_CONTEXT.md`; other documents must link to or summarize that source without maintaining competing numbered lists.
2. **Website Builder is an independent bounded context**, separate from Content. Content owns editorial content and its lifecycle. Website Builder owns page composition, structured page representation, blocks/components, reusable components, themes/templates, preview, and builder-specific page presentation configuration. The boundary and structured-data rules in ADR 0007 remain in force.
3. **Platform is not a bounded context.** Platform concerns that are genuinely cross-cutting and not domain-owned are classified as **Platform Infrastructure**. Examples include shared logging, cache, queue infrastructure, Event Bus plumbing, Outbox relay infrastructure, monitoring, tracing, and technical runtime configuration. This classification does not grant Platform Infrastructure ownership of domain data or business rules.
4. The 22 contexts, in canonical order, are: Identity, Content, Website Builder, Experience, Commerce, CRM, Inventory, Logistics, Business Rules, Workflow, Automation, Payment, Document, Notification, Messaging, Asset, Search, Analytics, AI Operations, Scheduling, Integration, and Subscription.
5. **Settings and URL remain unresolved supporting modules/capabilities** until a code-and-data ownership audit determines whether each belongs to an existing context, represents a domain capability, or is technical infrastructure. Neither is automatically assigned to Platform Infrastructure, and neither is counted as a bounded context by this ADR.
6. This is a documentation and architecture-classification decision. It does not authorize speculative module scaffolding, database changes, migrations, or changes to runtime behavior.

## Consequences

- All architecture documents must use the same 22-context count and the canonical order in `MASTER_CONTEXT.md`.
- Website Builder must be modeled and implemented as a separate context when its vertical slice is approved; this ADR does not claim that its module already exists.
- Platform Infrastructure must remain cross-cutting and must not become a catch-all owner for domain responsibilities.
- Settings and URL require an explicit ownership audit before implementation boundaries are changed.
- Architecture tests and subsequent context audits must validate actual code, persistence, contracts, and dependencies; documentation alignment alone does not prove implementation completeness.
