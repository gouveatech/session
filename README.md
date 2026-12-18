# GouveaTech Session

Secure PHP session lifecycle management for the GouveaTech Framework.

- PHP 8.1–8.5, Composer 2 and PSR-4.
- Native PHP session storage with an extensible `SessionStoreInterface`.
- Secure cookie defaults, strict session IDs and cookie-only transport.
- Session ID regeneration, invalidation, idle expiration and absolute expiration.
- Core scoped services and a PSR-15 middleware for the GouveaTech HTTP pipeline.
- MIT license.

## Installation

```sh
composer require gouveatech/session:^0.1.0 gouveatech/http:^0.1.0
```

The package requires PHP `>=8.1 <8.6` and `ext-session`. It reuses `gouveatech/core` for provider and request-scope lifecycles and `gouveatech/security` for validated cookie options. It does not implement authentication, login/logout policy, user persistence, or authorization.

## Quick Start

Create a Core application and register the Session provider before the HTTP provider. The middleware starts a scoped session, makes it available as a PSR-7 request attribute, and adds the session cookie to the PSR response.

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

CSRF token generation remains in `gouveatech/security`. The session middleware opens the native PHP session before route middleware/handlers run, so `CsrfProtector` with `NativeSessionCsrfTokenStore` can use that session. Protect every state-changing request and keep `GET` read-only. This package does not duplicate token generation or validation.

## Storage and concurrency

The default `NativePhpSessionStore` uses PHP's configured session handler, strict mode and PHP's per-session locking. The PSR middleware owns the native session for the request and closes it before returning. PHP native sessions use process-global runtime state; concurrent requests or Fibers in the same long-running worker cannot share this adapter safely. Use a custom `SessionStoreInterface` implementation for asynchronous or distributed runtimes.

Custom stores must create unpredictable, validated identifiers; isolate data by identifier; atomically serialize updates for one identifier from `start()` to `close()`; honor the configured idle/absolute expiration; and make `destroy()` invalidate the identifier. The package cannot enumerate or revoke all sessions for one user because user identity and persistence are outside its scope. Native file cleanup depends on PHP garbage-collection settings and `session.gc_maxlifetime`; deployments sharing a save path should use compatible lifetime settings.

Use the PSR request and response objects as the application boundary. Do not retain session managers after the request scope, serialize session data containing secrets, put IDs in URLs, or log session identifiers and attribute values. The native adapter clears PHP session globals when it closes.

## Development

```sh
composer install
composer check
composer demo
```

`composer check` runs strict Composer validation, platform checks, PHP lint, PHPUnit, PHPStan, and the locked dependency audit. CI covers PHP 8.1–8.5 on Ubuntu and Windows.
