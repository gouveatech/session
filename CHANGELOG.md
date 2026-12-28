# Changelog

## [0.2.2] - 2026-12-28

- Composer requirements now accept the source-available releases of the GouveaTech libraries: `gouveatech/core` ^0.1.0 || ^0.2.1, `gouveatech/security` ^0.1.0 || ^0.2.0.
  Without this, this package could not be installed together with their newer versions.
- `LICENSE` now names this release among the versions it applies to. The license terms are unchanged.
- PHP code, APIs and behavior are unchanged.

## [0.2.1] - 2026-12-28

Corrects the GitHub Release checksum asset to use the portable archive filename,
so `sha256sum -c` works after downloading the ZIP and checksum together. The
development consumer check now tests the public DataLayer `^0.3.0` release.
Runtime code, public APIs and runtime dependencies are unchanged.

## [0.2.0] - 2026-12-28

License-only release. Applies the MIT License, Commons Clause 1.0 and the
GouveaTech Commercial Integration and Attribution Addendum 1.0. The combined
terms are source-available and permit integration into commercial applications
and SaaS while restricting independent resale of the library or a substantially
equivalent derivative. Runtime code, public APIs and dependencies are
unchanged. The published `0.1.1` release remains under its original MIT terms.

## [0.1.1] - 2026-12-22

Additive release: every public contract of 0.1.0 is unchanged.

### Added

- `DistributedSessionStore`: distributed sessions with per-session locks (atomic acquisition, owner token, lease expiry and renewal), writes fenced by owner and version, strict 256-bit identifiers, rotation that kills the old identifier at once, authoritative destruction and bounded waits (`SessionLockTimeoutException`).
- `PdoSessionBackend` for MySQL, PostgreSQL and SQLite over PDO or a DataLayer connection (`fromDataLayer()`), with explicit schemas (`PdoSessionSchema`), no DDL at runtime and refusal to run inside a consumer transaction.
- `RedisSessionBackend` with one Lua script per operation on one key (cluster-safe) and native TTL; `RedisClientInterface` with an ext-redis adapter. Redis stays optional.
- `SessionNamespace` (application and tenant isolation through namespaced SHA-256 storage keys) and `TenantSessionNamespace` for `gouveatech/multitenant`, failing closed without a tenant.
- `SerializedPayloadCodec` and `EncryptedPayloadCodec` (`gouveatech/encryption`, payload bound to purpose, tenant, application and record key).
- `SessionGarbageCollector`, `DistributedSessionOptions`, `MillisecondClockInterface`, `SessionConflictException`, `SessionLockTimeoutException` and `SessionCodecException`.
- Concurrency tests with several processes against real Redis 7.4, MySQL 8.4, PostgreSQL 17 and SQLite; integration test with the published Core, HTTP, Authentication, Authorization, Multitenant, DataLayer and Encryption packages.
- Isolated Composer consumer and minimal-installation checks; SECURITY.md, architecture, threat model and AI notes.

### Fixed

- `SessionCsrfTokenStore` delegated to Security's native token store, which reads `$_SESSION`, so CSRF tokens failed with any non-native store. It now stores tokens through the session manager under the same key; tokens issued by 0.1.0 stay valid.
- Static analysis errors in `examples/http/demo.php` and `scripts/lint.php`; the HTTP example now also runs from `vendor/`.

## [0.1.0] - 2026-12-18

First public stable release.

- Add secure native PHP session storage with strict, cookie-only session IDs.
- Add configurable Secure, HttpOnly and SameSite cookie settings with safe defaults.
- Add session ID regeneration, current-session invalidation, idle expiration and absolute expiration.
- Add bounded scalar/array session attributes and an extensible storage contract.
- Add Core scoped provider and PSR-15 middleware integration for GouveaTech HTTP.
- Reuse GouveaTech Security cookie validation and CSRF session adapter; do not duplicate CSRF token logic.
- Open sessions lazily, abort partial changes after handler failures, and protect session responses from shared-cache storage.
- Recover from a corrupt native payload without exposing its old attributes, preserve the exact PHP session global state, and bound clock-skew tolerance.
- Support the `__Secure-` and `__Host-` cookie prefixes with their required attributes.
- Add unit, native-session and HTTP integration coverage for lifecycle, request isolation, rollback and cache policy.
- Keep the native adapter's pre-output guard: PHP permits a raw cookie-free start after output but rejects required session name/ID/security-setting changes and ID rotation after output.
- Protect custom-store aborts from becoming commits during automatic Core scope cleanup; require retry-safe aborts and resource release.
- Document O6: custom-store exception chains may contain sensitive diagnostics and must not be exposed in HTTP responses or unsanitized logs.
- Document O7: a custom store delegating to PHP's native handler cannot suppress shutdown persistence if its abort fails without aborting the native session.
