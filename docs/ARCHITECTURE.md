# Architecture

## Layers

```
SessionMiddleware (PSR-15)  ──►  SessionManager (expiry, rotation, invalidation, validation)
SessionServiceProvider (Core scoped service)      │
                                                  ▼
                                   SessionStoreInterface
                        ┌─────────────────┴─────────────────┐
              NativePhpSessionStore              DistributedSessionStore
              (PHP session handler)               │ namespace, lock, codec
                                                  ▼
                                      SessionBackendInterface
                         ┌────────────────────────┴───────────────┐
                 PdoSessionBackend                        RedisSessionBackend
                 (MySQL, PostgreSQL, SQLite;              (one Lua script per operation,
                  PDO or DataLayer)                        RedisClientInterface)
```

- **SessionManager** owns the session policy: idle and absolute expiry, clock-skew bounds, attribute validation, rotation and invalidation. It is store-agnostic and unchanged from `0.1.0`.
- **SessionStoreInterface** is the storage contract of `0.1.0`. `DistributedSessionStore` is a new implementation of it.
- **DistributedSessionStore** turns the store contract into backend calls: it resolves the namespace, derives the storage key, acquires and renews the lock, encodes the payload, and performs the fenced write. It keeps no static or global state; one instance serves one request.
- **SessionBackendInterface** is a small set of atomic operations on one record. Each operation is a single statement (SQL) or a single script (Redis), so its atomicity does not depend on transactions.

## Record

| Field | Meaning |
|---|---|
| `session_key` | SHA-256 of the namespace and identifier |
| `payload` | Encoded attributes (base64 in SQL) |
| `version` | Incremented on every committed write; `0` means created but never written |
| `expires_at` | Milliseconds; idle timeout plus margin from the last write |
| `lock_owner` | Random 128-bit token of the request holding the lock, or empty |
| `lock_expires_at` | Milliseconds; end of the current lease |

Lock and data live in the same record. A separate lock (for example the Cache package's lock backend) would not let the write check ownership and version atomically, so it could not fence stale writes.

## Operations

| Operation | Effect | Atomic condition |
|---|---|---|
| `lock` | Take the lease and read payload and version | record live, version ≥ 1, no live lease held by another owner |
| `create` | Insert a new record locked by the owner | key absent |
| `renew` | Extend the lease | caller owns an unexpired lease |
| `write` | Store payload, version + 1, new expiry, clear the lock | caller owns an unexpired lease and version unchanged |
| `release` | Clear the lock (delete if never written) | caller owns the lock |
| `delete` | Remove the record | none (authoritative) |
| `collectGarbage` | Delete expired, unlocked records in batches | `expires_at` passed and no live lease |

The PDO `lock` is an `UPDATE ... WHERE` with the condition above. When it affects no row, the backend reads the row to tell busy from missing, and retries the update if the row turned out to be free (another request released it between the two statements). If the update succeeds but the owner loses the lease before the payload read, the backend rechecks the record and reports a live record as busy instead of missing. These checks prevent a race from silently replacing a live session with an empty one; `PdoLockRaceTest` covers both interleavings.

## Request lifecycle

1. `start()` resolves the namespace. If the requested identifier is well formed, it tries `lock` on its key, polling every `retryIntervalMilliseconds` up to `lockWaitMilliseconds`; `Busy` past the deadline raises `SessionLockTimeoutException`. `Missing`, an undecodable payload, or a malformed identifier leads to `create` with a fresh identifier.
2. Reads and writes act on the in-memory attributes. A session operation renews the lease once half of it has elapsed; no background heartbeat runs during handler work. If the lease expires before another session operation or the final write, renewal or commit fails closed with `SessionConflictException`, even before takeover, and pending changes are discarded. Configure the lease for expected blocking work.
3. `regenerate()` creates the new record locked by the same owner, then deletes the old one.
4. `close()` encodes and performs the fenced `write`. A refused write raises `SessionConflictException`; the changes are discarded.
5. `abort()` releases the lock without writing. `destroy()` deletes the record.

## Integrations

- **Core:** `SessionServiceProvider` registers the manager as a scoped service; pass a factory that returns a new `DistributedSessionStore` per scope.
- **Multitenant:** `TenantSessionNamespace::resolver()` reads `TenantScope::current()` on every `start()`, so tenants never share a record.
- **DataLayer:** `PdoSessionBackend::fromDataLayer()` runs through `DataLayerSqlExecutor` and honors the connection's transaction state.
- **Encryption:** `EncryptedPayloadCodec` wraps any codec with an `EncryptorInterface&DecryptorInterface`.
- **Security:** `SessionCsrfTokenStore` implements Security's `CsrfTokenStoreInterface` on top of any session manager.
- **Authentication:** login calls `regenerate()` through the manager; tested with the published `gouveatech/authentication` 0.1.1.

## Design decisions

- **Version 0.1.1, not 0.2.0.** The published `gouveatech/authentication` 0.1.1 requires `gouveatech/session ^0.1.0`. A 0.2.0 would split the ecosystem until Authentication is republished. All changes are additive, so a patch-level candidate keeps every consumer compatible.
- **Strict identifiers only.** Lazy session creation on an unknown identifier would let an attacker fix the identifier.
- **Native TTL in Redis.** Records expire by themselves; garbage collection is a no-op there.
- **Single key per session in Redis.** Each script touches one key, so it works on Redis Cluster without hash tags.
