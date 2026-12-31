# ADR 0008 — Single-Site Type and Capability Profiles

- **Status:** Accepted
- **Date:** 2026-10-08
- **Deciders:** Product Owner, Engineering

## Context

Arshida V1 configures exactly one website per deployment/account. That website can be personal, corporate, commerce, service, education, or news in nature. Its type determines the initial capability profile so an ordinary corporate or personal site does not enable commerce, reservation, or education features unnecessarily. This is configuration of exactly one site per account/deployment. Multi-site creation, membership, and management are out of scope and must not be introduced.

The common content foundation is shared, while specialized capabilities are layered on top.

## Decision

### 1. Site type is a product configuration, not a bounded context

Initial site types are:
- personal
- corporate
- commerce
- service
- education
- news

Reservation is a specialized capability and may be enabled where required; it is not required to create a separate foundational CMS.

### 2. Core CMS is shared

Personal and corporate sites receive:
- Pages
- Blog categories
- Blog tags
- Posts

Commerce, service, and education sites receive the same content foundation plus their specialized capability set.

### 3. Capability profiles control provisioning

The relationship is:
Site Type -> Capability Profile -> Enabled/Provisioned Capabilities

The selected profile controls what is installed, enabled, provisioned, exposed in the admin UI, and made available to the public application.

The single configured site must not provision unrelated capabilities merely because those features exist in Arshida.

### 4. Capabilities remain independently addressable

Site type is not equivalent to module/context. The one configured site can later enable an additional capability through an explicit application operation. This does not create another site. Existing site data must remain valid when capabilities are added or removed.

### 5. Education uses contextual positions

Education introduces people who may act as Student or Instructor. A person is not permanently modeled as one of these positions.

A person can switch position according to the active context (for example, a person may be an instructor in one class and a student in another). Position switching changes the permissions and available capabilities loaded for that context; it does not require duplicate user accounts.

### 6. Commerce pricing is rule-driven

Commerce pricing must support measurable products and services without hard-coded per-product implementations. The pricing model must support:
- SI-compatible units and conversions
- length, volume, mass/weight, dimensions, perimeter, area, external surface area, and distance
- minimum quantities
- unit/base price
- measurement-based formulas
- quantity multiplication
- coupons/discount rules
- tax
- shipping/transfer costs
- final payable total

The pricing engine must expose explicit calculation inputs and outputs and remain independent from the presentation layer.

### 7. Commerce order lifecycle

Cart -> pricing/discount -> tax -> shipping -> payment intent/gateway -> payment verification -> order finalization -> fulfillment status -> archival.

Order management must support confirmation, rejection, cancellation, shipment/fulfillment, completion, and archival.

### 8. Notifications are event-driven

Transactional and administrative notifications (SMS/email) are triggered from domain/application events and must support separate templates/rules for customer status, payment, management, and scheduled/occasion notifications.

Notification delivery is not embedded in the Order aggregate.

## Consequences

- The one-site installation/provisioning stays lean and deterministic.
- CMS remains reusable across site types.
- Specialized capabilities can evolve independently.
- Education avoids duplicate identities while allowing contextual roles.
- Commerce pricing can support complex measurable goods/services without custom code per product.
- The implementation must validate capability provisioning and dependency boundaries before scaling specialized contexts.

## Architecture status update — 2027-01-01

The current product target is a **single installation with one website and one application database**. Multi-tenancy and multi-site hosting are not supported product capabilities. A single installation still supports multiple users, roles, groups, permissions, content authors, and site administrators; these must not be removed as part of tenant-scope cleanup.

Legacy tenant-scoped schemas are converted through forward-only, data-preserving migrations. Conversion must preflight uniqueness collisions and stop without deleting or arbitrarily selecting rows. The tenant discriminator columns and tenant-leading indexes may be removed only after equivalent installation-wide constraints and indexes are established. Historical content, audit records, media, and delivery history must be retained.
