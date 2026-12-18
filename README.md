# GouveaTech Session

Secure PHP session lifecycle management for the GouveaTech Framework.

- PHP 8.1–8.5, Composer 2 and PSR-4.
- Native PHP session storage with an extensible `SessionStoreInterface`.
- Secure cookie defaults, strict session IDs and cookie-only transport.
- Session ID regeneration, invalidation, idle expiration and absolute expiration.
- Core scoped services and a PSR-15 middleware for the GouveaTech HTTP pipeline.
- MIT license.

Version `0.1.0` is the first public release of this package.

## Installation

```sh
composer require gouveatech/session:^0.1.0 gouveatech/http:^0.1.0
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

CSRF token generation and validation remain in `gouveatech/security`. Use `SessionCsrfTokenStore` to activate the request session lazily while reusing Security's existing native session token store:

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

Protect every state-changing request and keep `GET` read-only. The adapter does not duplicate token generation or validation.

## Request completion and response caching

The middleware commits session changes only after the request handler succeeds. If the handler throws, the middleware aborts its uncommitted changes; calling `$session->close()` inside a handler defers the final commit until request completion. Explicit invalidation remains effective if later work fails. A custom `SessionStoreInterface` must implement `abort()` so it discards uncommitted updates, releases its resources, and never restores an identifier already invalidated by rotation or destruction. `abort()` must be safe to retry. After an abort has been requested, `close()` must never commit the pending changes.

When a request uses a session, its response receives `Cache-Control: private, no-store` and `Vary: Cookie`. Existing `Vary` fields and restrictive cache directives are retained; permissive `public`, `immutable`, positive `max-age`, and positive `s-maxage` directives are removed. A preexisting `Vary: *` is preserved. Requests that do not use a session do not create a store record or receive a session cookie or session cache policy.

## Storage and concurrency

The default `NativePhpSessionStore` uses PHP's configured session handler, strict mode and PHP's per-session locking. The PSR middleware owns the native session for the request and closes it before returning. PHP native sessions use process-global runtime state; concurrent requests or Fibers in the same long-running worker cannot share this adapter safely. Use a custom `SessionStoreInterface` implementation for asynchronous or distributed runtimes.

Cookie names may use `__Secure-` only with `Secure=true`. The `__Host-` prefix additionally requires `Path=/` and no `Domain`. The middleware transports cookies through PSR-7 responses and the native adapter disables PHP's own cookie and cache-limiter headers. Although PHP can start a raw cookie-free session after output, this adapter must also set the session name, request identifier and security settings; PHP rejects those changes after output. It therefore starts the configured session before output and keeps the pre-output guard. PHP also refuses to rotate an identifier after output, so call `regenerate()` before emitting output. In the normal HTTP pipeline, return a PSR response and let the emitter send it after the handler completes; direct `echo` or `flush` can prevent the response cookie from being emitted. If PHP reports the specific session-payload decode warning, the adapter discards the corrupt payload and starts a new empty session; other session-handler warnings and storage failures fail closed.

The manager tolerates at most 60 seconds of observed clock skew between store users. Larger future timestamps reset the session. The allowance is included when checking idle and absolute expiration, so it can expire a session early when clocks disagree but does not extend either configured lifetime. Keep node clocks synchronized in distributed deployments.

Custom stores must create unpredictable, validated identifiers; isolate data by identifier; atomically serialize updates for one identifier from `start()` through `close()` or `abort()`; honor the configured idle/absolute expiration; make `abort()` discard partial changes and release all owned locks/resources; and make `destroy()` invalidate the identifier. A failed `abort()` must remain safe to retry, and a later `close()` must discard rather than commit. The framework wraps provider-created stores with `SessionStoreLifecycleGuard`: after abort or destruction, automatic scope cleanup cannot turn a failed abort into a commit, and further reads or writes through that store are rejected. The guard relies on the custom store honoring this contract.

The package cannot enumerate or revoke all sessions for one user because user identity and persistence are outside its scope. Native file cleanup depends on PHP garbage-collection settings and `session.gc_maxlifetime`; deployments sharing a save path should use compatible lifetime settings.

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

`composer check` runs strict Composer validation, platform checks, PHP lint, PHPUnit, PHPStan, and the locked dependency audit. CI covers PHP 8.1–8.5 on Ubuntu and Windows.
