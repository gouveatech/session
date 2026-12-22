<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Http;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Exception\ScopeCleanupException;
use GouveaTech\Core\Lifecycle\WorkUnitType;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Middleware\ErrorHandlingMiddleware;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Http\SessionMiddleware;
use GouveaTech\Session\Provider\SessionServiceProvider;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Support\SessionIdValidator;
use GouveaTech\Session\Tests\Support\AbortFailingSessionStore;
use GouveaTech\Session\Tests\Support\FrozenClock;
use GouveaTech\Session\Tests\Support\MemorySessionState;
use GouveaTech\Session\Tests\Support\MemorySessionStore;
use LogicException;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class SessionMiddlewareTest extends TestCase
{
    public function testCoreScopeCleanupCannotCommitAfterPersistentCustomStoreAbortFailure(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(name: 'GTAbortScopeRegression');
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $sessionId = $seed->id();
        $seed->set('count', 2);
        $seed->close();
        $originalSession = $state->session($sessionId);
        $closeCallsBeforeRequest = $state->closeCalls;

        $application = new Application();
        $container = $application->container();
        $application->registerProvider(new SessionServiceProvider(
            $configuration,
            static fn () => new AbortFailingSessionStore($state),
            new FrozenClock(1000),
        ));
        $application->boot();

        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('GET', '/persistent-abort-failure')->withCookieParams([
            $configuration->name => $sessionId,
        ]);
        $handlerFailure = new LogicException('handler-private-detail');
        $handler = new class($handlerFailure) implements RequestHandlerInterface {
            public function __construct(private readonly LogicException $failure)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                if (!$session instanceof SessionManagerInterface) {
                    throw new LogicException('The request session is unavailable.');
                }
                $session->set('count', 999);

                throw $this->failure;
            }
        };

        try {
            $application->run(
                WorkUnitType::HTTP_REQUEST,
                static fn () => (new SessionMiddleware($container))->process($request, $handler),
                'session-abort-failure-regression',
            );
            self::fail('The handler and persistent abort failures should surface at scope cleanup.');
        } catch (ScopeCleanupException $failure) {
            self::assertInstanceOf(SessionStorageException::class, $failure->workFailure);
            self::assertInstanceOf(SessionStorageException::class, $failure->workFailure->getPrevious());
            self::assertSame($handlerFailure, $failure->workFailure->getAdditionalCause());
            self::assertCount(2, $failure->cleanupFailures);
            self::assertInstanceOf(SessionStorageException::class, $failure->cleanupFailures[0]);
            self::assertNull($failure->cleanupFailures[0]->getPrevious());
            self::assertInstanceOf(SessionStorageException::class, $failure->cleanupFailures[1]);
            self::assertInstanceOf(RuntimeException::class, $failure->cleanupFailures[1]->getPrevious());
            self::assertSame($failure->workFailure, $failure->getPrevious());
            self::assertStringNotContainsString('handler-private-detail', $failure->getMessage());
        } finally {
            $application->shutdown();
        }

        self::assertSame($originalSession, $state->session($sessionId));
        self::assertSame(3, $state->abortCalls);
        self::assertSame($closeCallsBeforeRequest, $state->closeCalls);
        self::assertSame(0, $state->openResources);
    }

    public function testAbortFailureRetainsHandlerFailureWithoutPersistingOrLeakingIt(): void
    {
        $state = new MemorySessionState();
        $configuration = new SessionConfiguration(name: 'GTAbortRegression');
        $seed = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $seed->start();
        $sessionId = $seed->id();
        $seed->set('count', 2);
        $seed->close();
        $originalSession = $state->session($sessionId);
        $closeCallsBeforeRequest = $state->closeCalls;
        $state->failAbortAfterRollback = true;
        $manager = new SessionManager(new MemorySessionStore($state), $configuration, new FrozenClock(1000));
        $container = new Container();
        $container->instance(SessionConfiguration::class, $configuration);
        $container->instance(SessionManagerInterface::class, $manager);
        $middleware = new SessionMiddleware($container);
        $psr17 = new Psr17Factory();
        $request = $psr17->createServerRequest('GET', '/abort-failure')->withCookieParams([
            $configuration->name => $sessionId,
        ]);
        $handlerFailure = new LogicException('handler-secret-diagnostic');
        $handler = new class($handlerFailure) implements RequestHandlerInterface {
            public function __construct(private readonly LogicException $failure)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                if (!$session instanceof SessionManagerInterface) {
                    throw new LogicException('The request session is unavailable.');
                }
                $session->set('count', 999);

                throw $this->failure;
            }
        };

        try {
            $middleware->process($request, $handler);
            self::fail('The combined handler and abort failure should be propagated.');
        } catch (SessionStorageException $failure) {
            self::assertSame('Session changes could not be discarded safely.', $failure->getMessage());
            self::assertInstanceOf(SessionStorageException::class, $failure->getPrevious());
            self::assertInstanceOf(\RuntimeException::class, $failure->getPrevious()->getPrevious());
            self::assertSame(
                'Injected memory-store abort failure after rollback.',
                $failure->getPrevious()->getPrevious()->getMessage(),
            );
            self::assertSame($handlerFailure, $failure->getAdditionalCause());
            self::assertStringNotContainsString('handler-secret-diagnostic', $failure->getMessage());

            $errors = new ErrorHandlingMiddleware(new ResponseFactory($psr17, $psr17));
            $errorHandler = new class($failure) implements RequestHandlerInterface {
                public function __construct(private readonly SessionStorageException $failure)
                {
                }

                public function handle(ServerRequestInterface $request): ResponseInterface
                {
                    throw $this->failure;
                }
            };
            $response = $errors->process($request, $errorHandler);

            self::assertSame(500, $response->getStatusCode());
            self::assertSame('Internal Server Error', (string) $response->getBody());
            self::assertStringNotContainsString('handler-secret-diagnostic', (string) $response->getBody());
            self::assertStringNotContainsString('abort failure after rollback', (string) $response->getBody());

            $debugResponse = (new ErrorHandlingMiddleware(new ResponseFactory($psr17, $psr17), true))
                ->process($request, $errorHandler);
            self::assertSame('Session changes could not be discarded safely.', (string) $debugResponse->getBody());
            self::assertStringNotContainsString('handler-secret-diagnostic', (string) $debugResponse->getBody());
        }

        self::assertSame($originalSession, $state->session($sessionId));
        self::assertSame(1, $state->abortCalls);
        self::assertSame($closeCallsBeforeRequest, $state->closeCalls);
    }

    public function testHttpRequestsReceiveScopedSessionsAndCookieHeaders(): void
    {
        $state = new MemorySessionState();
        $clock = new FrozenClock(1000);
        $sessionConfiguration = new SessionConfiguration(
            name: '__Host-GTHttpTest' . bin2hex(random_bytes(3)),
            sameSite: 'Strict',
            idleTimeoutSeconds: 60,
            absoluteLifetimeSeconds: 300,
        );
        $application = new Application();
        $container = $application->container();
        $http = new HttpServiceProvider(
            configureRoutes: static function (Router $router, Container $container): void {
                $responses = $container->get(ResponseFactory::class);
                if (!$responses instanceof ResponseFactory) {
                    throw new LogicException('The response factory is unavailable.');
                }
                $router->get('/public', static fn () => $responses->text('public'));
                $router->get('/cache', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->set('private_view', 'personal');

                    return $responses->text('personal', 200, [
                        'Cache-Control' => 'public, private="Set-Cookie", max-age=600, s-maxage=300, immutable, no-cache="Set-Cookie", extension="a,b"',
                        'Vary' => 'Accept-Encoding, Origin',
                    ]);
                });
                $router->get('/vary-all', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->set('private_view', 'personal');

                    return $responses->text('personal', 200, ['Vary' => '*']);
                });
                $router->get('/', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $count = $session->get('count', 0);
                    $count = is_int($count) ? $count + 1 : 1;
                    $session->set('count', $count);

                    return $responses->text((string) $count);
                });
                $router->get('/close', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->set('close_marker', 'saved');
                    $session->regenerate();
                    $session->close();

                    return $responses->text('closed');
                });
                $router->get('/fault', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->set('count', 999);
                    throw new LogicException('Injected handler failure.');
                });
                $router->get('/close-fault', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->set('count', 998);
                    $session->close();

                    throw new LogicException('Injected failure after requested close.');
                });
                $router->post('/logout', static function (ServerRequestInterface $request) use ($responses) {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        return $responses->text('session-missing', 500);
                    }
                    $session->invalidate();

                    return $responses->text('signed-out', 200, ['Set-Cookie' => 'theme=dark; Path=/']);
                });
            },
            middleware: [new SessionMiddleware($container)],
        );
        $application->registerProvider(new SessionServiceProvider(
            $sessionConfiguration,
            static fn () => new MemorySessionStore($state),
            $clock,
        ));
        $application->registerProvider($http);
        $application->boot();

        try {
            $requests = $container->get(ServerRequestFactoryInterface::class);
            if (!$requests instanceof ServerRequestFactoryInterface) {
                throw new LogicException('The request factory is unavailable.');
            }

            $public = $http->kernel()->handle($requests->createServerRequest('GET', '/public'));
            self::assertSame('public', (string) $public->getBody());
            self::assertSame([], $state->sessions);
            self::assertSame([], $public->getHeader('Set-Cookie'));

            $cacheResponse = $http->kernel()->handle($requests->createServerRequest('GET', '/cache'));
            $cacheControl = implode(', ', $cacheResponse->getHeader('Cache-Control'));
            self::assertStringContainsString('private', $cacheControl);
            self::assertStringContainsString('no-store', $cacheControl);
            self::assertMatchesRegularExpression('/(?:\\A|,\\s*)private(?:,|\\z)/i', $cacheControl);
            self::assertStringContainsString('no-cache="Set-Cookie"', $cacheControl);
            self::assertStringContainsString('extension="a,b"', $cacheControl);
            self::assertStringNotContainsString('public', $cacheControl);
            self::assertStringNotContainsString('max-age=600', $cacheControl);
            self::assertStringNotContainsString('s-maxage=300', $cacheControl);
            self::assertStringNotContainsString('immutable', $cacheControl);
            $vary = implode(', ', $cacheResponse->getHeader('Vary'));
            self::assertStringContainsString('Accept-Encoding', $vary);
            self::assertStringContainsString('Origin', $vary);
            self::assertStringContainsString('Cookie', $vary);

            $varyAll = $http->kernel()->handle($requests->createServerRequest('GET', '/vary-all'));
            self::assertSame(['*'], $varyAll->getHeader('Vary'));

            $first = $http->kernel()->handle($requests->createServerRequest('GET', '/'));
            self::assertSame('1', (string) $first->getBody());
            $setCookie = $first->getHeader('Set-Cookie');
            self::assertCount(1, $setCookie);
            self::assertStringContainsString('; Secure', $setCookie[0]);
            self::assertStringContainsString('; HttpOnly', $setCookie[0]);
            self::assertStringContainsString('; SameSite=Strict', $setCookie[0]);
            self::assertStringContainsString('; Path=/', $setCookie[0]);
            self::assertStringNotContainsString('; Domain=', $setCookie[0]);
            $matched = preg_match('/\A' . preg_quote($sessionConfiguration->name, '/') . '=([A-Za-z0-9%,-]+);/', $setCookie[0], $match);
            self::assertSame(1, $matched);
            $sessionId = SessionIdValidator::fromCookieValue($match[1]);
            if ($sessionId === null) {
                self::fail('The session cookie did not contain a valid identifier.');
            }

            $withCookie = $requests->createServerRequest('GET', '/')->withCookieParams([
                $sessionConfiguration->name => $sessionId,
            ]);
            $second = $http->kernel()->handle($withCookie);
            self::assertSame('2', (string) $second->getBody());

            $withoutCookie = $http->kernel()->handle($requests->createServerRequest('GET', '/'));
            self::assertSame('1', (string) $withoutCookie->getBody());

            $failed = $http->kernel()->handle($requests->createServerRequest('GET', '/fault')->withCookieParams([
                $sessionConfiguration->name => $sessionId,
            ]));
            self::assertSame(500, $failed->getStatusCode());
            self::assertArrayHasKey($sessionId, $state->sessions);
            $failedSession = $state->session($sessionId);
            self::assertIsArray($failedSession);
            self::assertSame(2, $failedSession['count'] ?? null);
            self::assertSame([], $failed->getHeader('Set-Cookie'));

            $failedAfterClose = $http->kernel()->handle($requests->createServerRequest('GET', '/close-fault')->withCookieParams([
                $sessionConfiguration->name => $sessionId,
            ]));
            self::assertSame(500, $failedAfterClose->getStatusCode());
            $stillOriginal = $state->session($sessionId);
            self::assertIsArray($stillOriginal);
            self::assertSame(2, $stillOriginal['count'] ?? null);
            self::assertArrayNotHasKey('close_marker', $stillOriginal);
            self::assertSame([], $failedAfterClose->getHeader('Set-Cookie'));

            $closed = $http->kernel()->handle($requests->createServerRequest('GET', '/close')->withCookieParams([
                $sessionConfiguration->name => $sessionId,
            ]));
            self::assertSame(200, $closed->getStatusCode());
            self::assertSame('closed', (string) $closed->getBody());
            $closedCookie = $closed->getHeader('Set-Cookie')[0] ?? '';
            self::assertNotSame('', $closedCookie);
            $matchedClosedCookie = preg_match('/\A' . preg_quote($sessionConfiguration->name, '/') . '=([A-Za-z0-9%,-]+);/', $closedCookie, $closedMatch);
            self::assertSame(1, $matchedClosedCookie);
            $rotatedId = SessionIdValidator::fromCookieValue($closedMatch[1]);
            if ($rotatedId === null) {
                self::fail('The closed session cookie did not contain a valid identifier.');
            }
            self::assertNotSame($sessionId, $rotatedId);
            self::assertArrayHasKey($rotatedId, $state->sessions);
            self::assertArrayNotHasKey($sessionId, $state->sessions);

            $logout = $http->kernel()->handle($requests->createServerRequest('POST', '/logout')->withCookieParams([
                $sessionConfiguration->name => $rotatedId,
            ]));
            self::assertSame('signed-out', (string) $logout->getBody());
            self::assertCount(2, $logout->getHeader('Set-Cookie'));
            self::assertStringContainsString('theme=dark', $logout->getHeader('Set-Cookie')[0]);
            self::assertStringContainsString('Max-Age=0', $logout->getHeader('Set-Cookie')[1]);
        } finally {
            $application->shutdown();
        }
    }

}
