# Single-Site Type & Capability Profiles

## Product model

Arshida V1 manages one website per deployment/account. This model configures that single website; it is not a multi-site CMS and does not provide a site registry or multi-site administration. The common website foundation is separated from specialized capabilities.

Site Type -> Capability Profile -> Enabled/Provisioned Capabilities

## Site profiles

| Site type | Core content | Specialized capabilities |
|---|---|---|
| Personal | Pages, Blog Categories, Blog Tags, Posts | None by default |
| Corporate | Pages, Blog Categories, Blog Tags, Posts | None by default |
| Commerce | Core content | Commerce |
| Service | Core content | Service |
| Education | Core content | Education |
| Any eligible profile | Existing capabilities | Reservation when explicitly enabled |

## Commerce capability

Commerce is composed of independently testable concerns:
- Catalog and categories
- Products
- Measurement/pricing rules
- Coupons
- Tax
- Shipping/transfer
- Payment gateway integration
- Payment verification
- Order lifecycle
- Customer order management
- Transactional notifications

### Measurement pricing

A product may define a measurement basis and calculation rule. Supported measurement families include SI-compatible length, volume, mass/weight, dimensions, perimeter, area, external surface area, and distance.

The calculation pipeline is:
measurement -> normalized unit -> formula -> unit/base price -> quantity -> discounts -> tax -> shipping -> final total

Minimum quantities and coupon rules are first-class inputs.

## Education capability

Education introduces contextual positions rather than permanent user types.

Person -> Position -> Context

A person can be Instructor in one class/context and Student in another class/context.

Position switching must be explicit and must load the permissions and available operations for the active position. It must not require duplicate accounts.

## Provisioning rules

1. The single site's profile provisions only its declared capabilities and dependencies.
2. Optional capabilities are not installed merely because another profile uses them.
3. Enabling a capability later is an explicit application operation.
4. Capability dependencies are declared, validated, and tested.
5. Removing a capability cannot silently destroy its owned data.
6. Cross-context access uses public application contracts and domain events only.
7. Internal tenant/account isolation applies to all tenant-owned capability configuration; it must not be used to introduce multiple website records under one account.

## Implementation order

1. Define profile/capability contracts and dependency rules.
2. Implement profile selection and persistence.
3. Implement provisioning/enablement application service.
4. Add architecture and feature tests.
5. Validate with Personal, Corporate, Commerce, and Education fixtures.
6. Only then expand the specialized vertical slices.