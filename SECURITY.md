# Security Policy

## Supported versions

Security fixes target the latest published stable release. Consumers should use the latest patch version in the `0.1.x` series; older patch releases may not receive fixes.

## Reporting a vulnerability

Do not post exploit details or sensitive information in a public issue. Use GitHub's private vulnerability reporting for this repository when it is available:

https://github.com/gouveatech/session/security/advisories/new

If it is unavailable, contact the GouveaTech maintainers through the organization profile and ask for a private channel. Include affected versions, reproduction steps and impact. Do not include real session identifiers, cookies, credentials, credential-bearing DSNs or customer data.

## Scope

This package manages the session lifecycle: identifiers, cookies, expiry, rotation, invalidation and storage. It does not authenticate users, decide authorization, or revoke all sessions of a user; those belong to `gouveatech/authentication`, `gouveatech/authorization` and the application.

## What the package guarantees

- **Identifiers.** New identifiers come from `random_bytes()` (256 bits in the distributed store). The distributed store looks up only 64-character lowercase hexadecimal identifiers and never adopts an identifier chosen by the client: an unknown, expired, malformed or undecodable identifier gets a fresh one. The native store runs PHP in strict, cookie-only mode.
- **Cookies.** Secure, HttpOnly and SameSite=Lax by default, host-only scope, `__Secure-`/`__Host-` prefixes validated. `SameSite=None` requires `Secure`.
- **Fixation.** `regenerate()` issues a new identifier and makes the old one unusable at once; call it after login and privilege changes. `invalidate()` destroys the session and expires the cookie.
- **Concurrency (distributed store).** Per-session locks are acquired atomically, carry an owner and a lease, and are released only by their owner. Writes are fenced by owner and version: a request that lost its lock cannot overwrite a newer session, and gets `SessionConflictException`. These properties are proved against real Redis 7.4, MySQL 8.4, PostgreSQL 17 and SQLite servers in CI with concurrent processes.
- **Isolation.** Storage keys are namespaced SHA-256 hashes of application, tenant and identifier. The same identifier cannot reach another application's or tenant's record. The Multitenant resolver fails closed when no tenant is current.
- **Failures.** Storage failures raise exceptions; there is no fallback to local or native storage. Changes of a failed request are discarded. HTTP responses never contain exception details.
- **Payloads.** The default codec deserializes with `allowed_classes => false` and validates every value; oversized payloads are refused. `EncryptedPayloadCodec` binds each payload to its purpose, tenant, application and record key.
- **No DDL at runtime.** The backends run no DDL and refuse to run inside a consumer transaction.

## What the package does not guarantee

- Protection if the shared store itself is compromised: anyone who can write the session table or Redis keys can change sessions. Use `EncryptedPayloadCodec` for confidentiality and integrity of payloads, and restrict the store's network access and accounts.
- Correct lease timing with unsynchronized clocks. Lease and expiry timestamps come from the application servers; keep them synchronized with NTP.
- Revocation of every session of a user, or listing sessions per user.
- Replay protection for stolen cookies. A stolen identifier is valid until rotation, logout or expiry; use HTTPS everywhere and keep cookies HttpOnly.

## Operational security

- Give the runtime database account only `SELECT`, `INSERT`, `UPDATE` and `DELETE` on the session table. Create the table with a separate migration account.
- Require authentication and TLS on Redis; use a dedicated logical database or key prefix per application.
- Never point the test environment variables (`GT_SESSION_*`) at a production server: the tests create and drop their own tables and keys, and refuse non-local hosts.
- Do not log session identifiers, cookies, payloads or full exception chains from custom stores.

See [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) for the threat analysis.
