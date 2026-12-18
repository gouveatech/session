# Changelog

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
