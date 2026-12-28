# GouveaTech Session

Secure PHP session lifecycle management for the GouveaTech Framework.

- PHP 8.1–8.5, Composer 2 and PSR-4.
- Native PHP session storage with an extensible `SessionStoreInterface`.
- Distributed sessions on Redis, MySQL, PostgreSQL and SQLite with per-session locking, fenced writes,
  strict identifiers, namespaces per application and tenant, and optional encryption at rest.
- Secure cookie defaults, strict session IDs and cookie-only transport.
- Session ID regeneration, invalidation, idle expiration and absolute expiration.
- Core scoped services and a PSR-15 middleware for the GouveaTech HTTP pipeline.
- Source-available combined terms: MIT + Commons Clause 1.0 + GouveaTech
  Commercial Integration and Attribution Addendum 1.0. Commercial applications
  and SaaS integrations are permitted; independent resale of the library or a
  substantially equivalent derivative is restricted.

Version `0.2.1` is the current source-available release; `0.2.0` introduced the new terms, and the published `0.1.1` release remains under its original MIT terms. Runtime code and public APIs are unchanged. The development consumer check targets DataLayer `^0.3.0`. See [Migration from 0.1.0](#migration-from-010) for the earlier feature release.

## Installation

```sh
composer require gouveatech/session:^0.2.0 gouveatech/http:^0.1.0
```

The package requires PHP `>=8.1 <8.6` and `ext-session`. It reuses `gouveatech/core` for provider and request-scope lifecycles and `gouveatech/security` for validated cookie options. It does not implement authentication, login/logout policy, user persistence, or authorization.

## Quick Start

Create a Core application and register the Session provider before the HTTP provider. The middleware attaches a lazy, scoped session manager as a PSR-7 request attribute. Native storage is opened only when a handler or CSRF store first uses the session; the middleware then adds its cookie to the PSR response.

```php
require __DIR__ . '/vendor/autoload.php';

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Http\SessionMiddleware;
use GouveaTech\Session\Provider\SessionServiceProvider;
use Psr\Http\Message\ServerRequestInterface;

$application = new Application();
$container = $application->container();
$configuration = new SessionConfiguration();
$http = new HttpServiceProvider(
    configureRoutes: static function (Router $router, Container $container): void {
        $responses = $container->get(ResponseFactory::class);
        $router->get('/', static function (ServerRequestInterface $request) use ($responses) {
            $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
            if (!$session instanceof SessionManagerInterface) {
                return $responses->text('Session unavailable.', 500);
            }

            $session->set('last_seen', time());
            return $responses->text('Session is active.');
        });
    },
    middleware: [new SessionMiddleware($container)],
);

$application->registerProvider(new SessionServiceProvider($configuration));
$application->registerProvider($http);
$application->boot();

try {
    $http->kernel()->handleGlobalsAndEmit(
        $container->get(\GouveaTech\Http\Factory\SapiRequestFactory::class),
        $container->get(\GouveaTech\Http\Emitter\SapiResponseEmitter::class),
    );
} finally {
    $application->shutdown();
}
```

The runnable HTTP integration example is `php examples/http/demo.php`. It sends two PSR requests through Core and HTTP, confirms that the session cookie carries the counter between requests, and invalidates the temporary session.

## Session operations

Use `SessionManagerInterface::REQUEST_ATTRIBUTE` to retrieve the scoped manager from a request. Store scalar values and nested arrays; objects, resources, non-finite floats, very deep arrays, and oversized payloads are rejected to keep native session deserialization predictable.

Call `$session->regenerate()` after a successful authentication or privilege change. Regeneration rotates the identifier while retaining the session data. Call `$session->invalidate()` when the current session must be destroyed; the middleware expires its cookie in the response. These operations do not authenticate a user or revoke other devices' sessions.

The defaults are `Secure`, `HttpOnly`, `SameSite=Lax`, host-only cookie scope, 30 minutes of inactivity, and a 12-hour absolute lifetime. `SameSite=None` requires `Secure=true`. Set `secure: false` only for an isolated local HTTP environment; production must use HTTPS.

## CSRF

CSRF token generation and validation remain in `gouveatech/security`. Use `SessionCsrfTokenStore` to keep CSRF tokens in the request session, whatever its store (native or distributed). It opens the session lazily and keeps the token list under the same key Security's native store uses:

```php
use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Csrf\SessionCsrfTokenStore;

$session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
if (!$session instanceof SessionManagerInterface) {
    throw new RuntimeException('Session middleware is not configured.');
}

$csrf = new CsrfProtector(new SessionCsrfTokenStore($session));
```

Protect every state-changing request and keep `GET` read-only. The adapter does not duplicate token generation or validation. Up to `0.1.0` it delegated to Security's `NativeSessionCsrfTokenStore`, which reads `$_SESSION` and therefore failed with any store other than the native one; `0.1.1` stores the tokens through `SessionManagerInterface` instead.

## Request completion and response caching

The middleware commits session changes only after the request handler succeeds. If the handler throws, the middleware aborts its uncommitted changes; calling `$session->close()` inside a handler defers the final commit until request completion. Explicit invalidation remains effective if later work fails. A custom `SessionStoreInterface` must implement `abort()` so it discards uncommitted updates, releases its resources, and never restores an identifier already invalidated by rotation or destruction. `abort()` must be safe to retry. After an abort has been requested, `close()` must never commit the pending changes.

When a request uses a session, its response receives `Cache-Control: private, no-store` and `Vary: Cookie`. Existing `Vary` fields and restrictive cache directives are retained; permissive `public`, `immutable`, positive `max-age`, and positive `s-maxage` directives are removed. A preexisting `Vary: *` is preserved. Requests that do not use a session do not create a store record or receive a session cookie or session cache policy.

## Storage and concurrency

The default `NativePhpSessionStore` uses PHP's configured session handler, strict mode and PHP's per-session locking. The PSR middleware owns the native session for the request and closes it before returning. PHP native sessions use process-global runtime state; concurrent requests or Fibers in the same long-running worker cannot share this adapter safely. Use `DistributedSessionStore` (see [Distributed sessions](#distributed-sessions)) or another custom `SessionStoreInterface` implementation for asynchronous or distributed runtimes.

Cookie names may use `__Secure-` only with `Secure=true`. The `__Host-` prefix additionally requires `Path=/` and no `Domain`. The middleware transports cookies through PSR-7 responses and the native adapter disables PHP's own cookie and cache-limiter headers. Although PHP can start a raw cookie-free session after output, this adapter must also set the session name, request identifier and security settings; PHP rejects those changes after output. It therefore starts the configured session before output and keeps the pre-output guard. PHP also refuses to rotate an identifier after output, so call `regenerate()` before emitting output. In the normal HTTP pipeline, return a PSR response and let the emitter send it after the handler completes; direct `echo` or `flush` can prevent the response cookie from being emitted. If PHP reports the specific session-payload decode warning, the adapter discards the corrupt payload and starts a new empty session; other session-handler warnings and storage failures fail closed.

The manager tolerates at most 60 seconds of observed clock skew between store users. Larger future timestamps reset the session. The allowance is included when checking idle and absolute expiration, so it can expire a session early when clocks disagree but does not extend either configured lifetime. Keep node clocks synchronized in distributed deployments.

Custom stores must create unpredictable, validated identifiers; isolate data by identifier; atomically serialize updates for one identifier from `start()` through `close()` or `abort()`; honor the configured idle/absolute expiration; make `abort()` discard partial changes and release all owned locks/resources; and make `destroy()` invalidate the identifier. A failed `abort()` must remain safe to retry, and a later `close()` must discard rather than commit. The framework wraps provider-created stores with `SessionStoreLifecycleGuard`: after abort or destruction, automatic scope cleanup cannot turn a failed abort into a commit, and further reads or writes through that store are rejected. The guard relies on the custom store honoring this contract.

The package cannot enumerate or revoke all sessions for one user because user identity and persistence are outside its scope. Native file cleanup depends on PHP garbage-collection settings and `session.gc_maxlifetime`; deployments sharing a save path should use compatible lifetime settings.

## Distributed sessions

`DistributedSessionStore` keeps sessions in a store shared by several application servers. It implements the same `SessionStoreInterface`, so `SessionManager`, `SessionMiddleware` and `SessionServiceProvider` work unchanged.

| Backend | Class | Requirements |
|---|---|---|
| MySQL 8.x | `PdoSessionBackend` | `ext-pdo`, `pdo_mysql` |
| PostgreSQL | `PdoSessionBackend` | `ext-pdo`, `pdo_pgsql` |
| SQLite | `PdoSessionBackend` | `ext-pdo`, `pdo_sqlite` (one host only: a SQLite file is not shared over a network) |
| DataLayer connection | `PdoSessionBackend::fromDataLayer()` | `gouveatech/datalayer` |
| Redis | `RedisSessionBackend` | `ext-redis`, or any client behind `RedisClientInterface` |

None of these is required: a project that uses only native sessions installs no extension or service for them.

### Schema (deployment step)

Create the table once, from a migration or deployment script, never during an HTTP request. The backend runs no DDL.

```php
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;

foreach (PdoSessionSchema::statements('mysql') as $sql) { // 'mysql', 'pgsql' or 'sqlite'
    $pdo->exec($sql);
}
```

The table (default `gt_sessions`, any name matching `[a-z][a-z0-9_]{0,47}`) holds one row per session: `session_key` (SHA-256 hex, primary key), `payload`, `version`, `expires_at`, `lock_owner` and `lock_expires_at`, plus an index on `expires_at` for garbage collection. The runtime account needs only `SELECT`, `INSERT`, `UPDATE` and `DELETE` on that table.

### Wiring

```php
use GouveaTech\Session\Provider\SessionServiceProvider;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;

$backend = new PdoSessionBackend($pdo); // a dedicated connection, see below
$application->registerProvider(new SessionServiceProvider(
    $configuration,
    static fn () => new DistributedSessionStore($backend, new SessionNamespace('billing-app')),
));
```

With Redis:

```php
use GouveaTech\Session\Storage\Backend\RedisSessionBackend;

$redis = new Redis();
$redis->connect('redis.internal', 6379, 2.0);
$backend = new RedisSessionBackend($redis, 'billing:session:');
```

Runnable examples with synthetic data: `php examples/distributed/sqlite-store.php` and, with a disposable server, `GT_SESSION_REDIS_HOST=127.0.0.1 php examples/distributed/redis-store.php`.

### Concurrency model

- One request owns a session from `start()` to `close()`/`abort()`. `start()` takes the record lock atomically (one conditional `UPDATE` or one Lua script); while another request holds it, the store waits up to `lockWaitMilliseconds` (default 10 s) and then throws `SessionLockTimeoutException`.
- Every lock has an owner (a random 128-bit token per request) and a lease (`lockTtlMilliseconds`, default 30 s). A lease that is not renewed expires, so a crashed worker never blocks a session forever. The store renews the lease on session operations after half of it has elapsed; there is no background heartbeat.
- `close()` writes and releases in one fenced operation: it succeeds only while the request owns an unexpired lease and the record version is unchanged. If a blocking operation outlives the lease without using the session, the next session operation or `close()` fails with `SessionConflictException`, even if another request has not taken over yet, and pending changes are discarded. Set the lease to cover expected blocking work. A newer session is never overwritten by an older request.
- `regenerate()` creates the new record and deletes the old one; a request still holding the old identifier can no longer write it. `destroy()` deletes the record whoever holds its lock.
- Strict mode: only 64-character lowercase hexadecimal identifiers are looked up, and an unknown, expired, malformed or undecodable one is replaced by a fresh random identifier. The store never adopts an identifier chosen by the client.
- Infrastructure failures raise `SessionStorageException` (or a subclass). There is no fallback to local storage.

`SessionLockTimeoutException`, `SessionConflictException` and `SessionCodecException` extend `SessionException`; the middleware turns them into a generic HTTP 500 without details.

### Namespaces, tenants and applications

The storage key is the SHA-256 of a versioned prefix, a length-prefixed encoding of the application and tenant (`SessionNamespace::canonical()`, so no two namespaces collide) and the identifier. The same identifier therefore points to different records in different applications or tenants, and the raw identifier is never stored. Application and tenant names accept `[A-Za-z0-9._:-]{1,128}`.

With `gouveatech/multitenant`, resolve the namespace from the current tenant on each request:

```php
use GouveaTech\Session\Integration\Multitenant\TenantSessionNamespace;

$store = new DistributedSessionStore($backend, TenantSessionNamespace::resolver($tenantScope, 'billing-app'));
```

The resolver fails closed: without a current tenant, `start()` throws, unless you pass `allowWithoutTenant: true` for routes that are explicitly tenant-less. Tenant identifiers longer than 128 characters are hashed.

### Encryption at rest

```php
use GouveaTech\Session\Storage\Codec\EncryptedPayloadCodec;

$store = new DistributedSessionStore($backend, $namespace, codec: new EncryptedPayloadCodec($cipher));
```

`$cipher` is a `gouveatech/encryption` cipher (`EncryptorInterface&DecryptorInterface`). The encryption context binds each payload to the purpose `gouveatech.session`, the tenant, the application and the record key, so a payload copied into another record does not decrypt. The default codec (`SerializedPayloadCodec`) uses `unserialize()` with `allowed_classes => false` and validates every value again.

### Maintenance

PDO backends delete expired rows with `SessionGarbageCollector`, from a scheduled job:

```php
use GouveaTech\Session\Storage\Distributed\SessionGarbageCollector;

$deleted = (new SessionGarbageCollector($backend))->collect(1000); // up to 1000 rows per call
```

Expired rows are already ignored before collection. Redis records carry a native TTL, so `collect()` returns 0 there.

### Connections and transactions

- Use a dedicated connection (or one outside any transaction). `PdoSessionBackend` refuses to run while the connection is inside a transaction, so it never commits, rolls back or joins the consumer's business transaction.
- Record timestamps come from the application servers' clocks. Keep them synchronized (NTP); a server whose clock is far ahead can take over leases early.
- One store instance serves one request. Two Fibers that open the same session in the same thread wait for each other's lock and time out; use different sessions or serialize them.

### Configuration

`DistributedSessionOptions`: `lockTtlMilliseconds` (100–600000, default 30000), `lockWaitMilliseconds` (0–120000, default 10000), `retryIntervalMilliseconds` (1–1000, default 25), `maxPayloadBytes` (1 KiB–16 MiB, default 256 KiB) and `expiryMarginSeconds` (0–86400, default 60). Records expire after the configured idle timeout plus the margin; `SessionManager` still enforces idle and absolute expiry on every request.

## Migration from 0.1.0

- No change is needed for native sessions. Every public class and method of `0.1.0` keeps its signature and behavior.
- `SessionCsrfTokenStore` now stores tokens through the session manager. It keeps the same session key, so tokens issued by `0.1.0` stay valid after the upgrade.
- `SystemClock` also implements the new `MillisecondClockInterface`.
- To move to distributed sessions: create the schema (or provision Redis), pass a `DistributedSessionStore` factory to `SessionServiceProvider`, and deploy. Existing native sessions are not migrated; users sign in again.

## Store failures and diagnostic data

When both a request handler and a store operation fail, the package preserves the underlying causes for diagnosis while returning a generic HTTP error. A custom store may include sensitive connection details, such as a DSN, in its exception message. Do not display exception chains, cleanup failures, or raw stack traces to users. Keep `display_errors` disabled in production and redact sensitive values before logging; do not log session identifiers or session attributes.

### Known limitations

- **O6 — sensitive custom-store diagnostics:** the exception chain can contain the original custom-store exception. If that exception message contains a secret, logging or displaying the full exception/trace can expose it. The HTTP error response does not include the cause, but the application must keep diagnostics protected and sanitized.
- **O7 — PHP native shutdown behavior in custom stores:** a custom store that delegates to PHP's native session handler cannot prevent PHP from writing active `$_SESSION` data at process shutdown if its `abort()` fails without successfully calling `session_abort()`. The lifecycle guard prevents a later framework `close()` from committing, but it cannot override PHP's process shutdown. Such a store violates the required abort contract and may persist partial changes. The bundled `NativePhpSessionStore` handles discard-on-close itself; custom stores must reliably discard changes and release resources on abort.

Use the PSR request and response objects as the application boundary. Do not retain session managers after the request scope, serialize session data containing secrets, put IDs in URLs, or log session identifiers and attribute values. The native adapter restores the previous `$_SESSION` value and whether that global existed when the session scope began, along with the PHP session name, identifier and settings it changed.

## Development

```sh
composer install
composer check
composer demo
```

`composer check` runs strict Composer validation, platform checks, PHP lint, PHPUnit, PHPStan, and the locked dependency audit. CI covers PHP 8.1–8.5 on Ubuntu and Windows, runs the distributed tests against disposable Redis 7.4, MySQL 8.4 and PostgreSQL 17 containers (a missing server fails the run instead of skipping it), and installs the package in isolated Composer consumers with and without the optional integrations.

To run the server tests locally against disposable servers, set `GT_SESSION_MYSQL_DSN`/`_USER`/`_PASSWORD`, `GT_SESSION_PGSQL_DSN`/`_USER`/`_PASSWORD` and `GT_SESSION_REDIS_HOST`/`_PORT`. Never point them at a production server: the tests create and drop their own tables and keys.

More: [SECURITY.md](SECURITY.md), [docs/ARCHITECTURE.md](docs/ARCHITECTURE.md), [docs/THREAT-MODEL.md](docs/THREAT-MODEL.md) and [docs/ai/README.md](docs/ai/README.md).
