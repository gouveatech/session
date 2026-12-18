# Changelog

## [0.1.0] - Unreleased

Initial release candidate.

- Add secure native PHP session storage with strict, cookie-only session IDs.
- Add configurable Secure, HttpOnly and SameSite cookie settings with safe defaults.
- Add session ID regeneration, current-session invalidation, idle expiration and absolute expiration.
- Add bounded scalar/array session attributes and an extensible storage contract.
- Add Core scoped provider and PSR-15 middleware integration for GouveaTech HTTP.
- Reuse GouveaTech Security cookie validation and CSRF session adapter; do not duplicate CSRF token logic.
- Add unit, native-session and HTTP integration coverage for lifecycle and request isolation.
