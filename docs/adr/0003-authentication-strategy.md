# ADR 0003 — Authentication Strategy

- **Status:** Accepted
- **Date:** 2026-09-11
- **Deciders:** Product Owner, Engineering

## Context

The Identity bounded context owns authentication. The Admin UI (React SPA) and the public Next.js site have different consumption patterns, and the AI agent must also authenticate through the same model. We needed an initial authentication mechanism without over-engineering.

## Decision

Use **Laravel Sanctum** as the initial authentication mechanism for the backend API.

- Token-based API authentication for the Admin SPA and machine/API consumers; the exact session/token usage pattern follows the Admin/API architecture and is documented with the Identity implementation.
- The AI agent authenticates through the same mechanism with its own explicit permission set (rules 12–14) — no separate "AI auth bypass."
- We will **not** introduce Laravel Passport or another authentication framework unless a concrete later requirement proves Sanctum insufficient.

## Consequences

- Minimal moving parts; first-class Laravel support; stateless tokens fit the SPA + API topology.
- Token lifecycle (issuance, revocation, expiry) must be designed during the Identity vertical slice.
- If OAuth2-provider needs or complex third-party clients emerge, this ADR must be revisited before adopting Passport.
