# Threat Model

## Assets

- Session identifiers (bearer credentials of an authenticated user).
- Session payloads (authentication state, CSRF tokens, application data).
- Isolation between applications and tenants sharing a store.
- Availability of sessions under concurrency and infrastructure failures.

## Trust boundaries

| Boundary | Trusted | Untrusted |
|---|---|---|
| Browser ↔ application | Configuration, server clock | Cookie values, request headers, everything the client sends |
| Application ↔ store | The store and its credentials (assumed not compromised) | Record contents are revalidated when decoded |
| Request ↔ request | Nothing is shared in memory | Other requests may hold, rotate or destroy the same session at any time |
| Tenant ↔ tenant | The tenant resolved by Multitenant | Tenant identifiers are encoded, never concatenated raw |

## Threats and mitigations

| # | Threat | Mitigation | Evidence |
|---|---|---|---|
| T1 | Session fixation: attacker plants a chosen identifier | Strict mode: unknown or malformed identifiers are replaced; `regenerate()` after login | `DistributedBackendTestCase` (forged and unknown identifiers), integration test with Authentication login |
| T2 | Lost update: a slow request overwrites a newer session | Fenced write on owner and version; `SessionConflictException` | Multi-process increments (6 workers × 15), takeover test, `PdoLockRaceTest` |
| T3 | Old identifier keeps working after rotation | `regenerate()` deletes the old record; concurrent holders cannot write it | Concurrent rotation test (exactly one heir), rotation tests per backend |
| T4 | Session survives logout | `destroy()` deletes regardless of lock holder | Concurrent destruction test, logout in integration test |
| T5 | Crashed worker blocks a session | Lease expiry; takeover after `lockTtlMilliseconds` | Crash-recovery process test |
| T6 | Cross-tenant or cross-application access with a valid identifier | Namespaced storage keys; fail-closed tenant resolver | Isolation tests per backend, integration test with Authorization strict multitenant |
| T7 | Payload tampering or object injection through the store | `allowed_classes => false`, value revalidation, size limit; optional authenticated encryption bound to the record | `PayloadCodecTest`, encrypted store tests |
| T8 | Silent downgrade to local storage on outage | No fallback; exceptions propagate; changes discarded | `DistributedStoreFailureTest`; infrastructure-failure and recovery test on every backend |
| T9 | Interference with the consumer's transactions | Backends refuse to run inside a transaction; no DDL at runtime | Transaction-refusal tests (PDO and DataLayer) |
| T10 | SQL injection through table name or keys | Table name allowlist; positional parameters; keys are hex hashes | `DistributedValuesTest`, backend validation tests |
| T11 | Redis key injection | Prefix allowlist; keys validated as 64-hex | `AdaptersTest` and Redis backend tests |
| T12 | Context leakage between requests or Fibers | No static state; one store per request; owner token per request | Fiber tests, request-isolation tests |
| T13 | Diagnostics leak secrets | Generic messages; HTTP 500 without details; trusted exception chains retain causes | `DistributedStoreFailureTest` asserts the store's message omits the backend's detail; `SessionMiddlewareTest` checks both causes while the response remains generic |
| T14 | CSRF tokens lost with non-native stores | `SessionCsrfTokenStore` uses the session manager | `SessionCsrfTokenStoreTest` (regression) |

## Residual risks and limitations

- **Clock skew.** Leases and expiry use application-server clocks. A node far ahead can take over a live lease; the victim's write is then refused (no data corruption), but the request fails. Keep clocks synchronized.
- **Compromised store.** Anyone with write access to the table or Redis can forge sessions. Encryption protects payloads, not the existence of records.
- **Same-session Fibers in one thread.** They wait for each other's lock and time out; this fails safe but is a limitation.
- **Native store and Fibers.** PHP native sessions are process-global; do not share them between concurrent Fibers.
- **Exception chains.** When handler execution and store cleanup both fail, the middleware retains both exceptions in a trusted diagnostic chain while keeping the HTTP response generic. Do not serialize or return chained exceptions to clients; underlying exception messages may contain sensitive operational details.
- **Stolen cookies.** A stolen identifier is valid until rotation, logout or expiry.
- **SQLite.** Suitable for one host; a SQLite file on network storage does not give reliable locking.
