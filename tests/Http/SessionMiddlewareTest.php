<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Http;

use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Http\SessionMiddleware;
use GouveaTech\Session\Provider\SessionServiceProvider;
use GouveaTech\Session\Support\SessionIdValidator;
use GouveaTech\Session\Tests\Support\FrozenClock;
use GouveaTech\Session\Tests\Support\MemorySessionState;
use GouveaTech\Session\Tests\Support\MemorySessionStore;
use LogicException;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;

final class SessionMiddlewareTest extends TestCase
{
    public function testHttpRequestsReceiveScopedSessionsAndCookieHeaders(): void
    {
        $state = new MemorySessionState();
        $clock = new FrozenClock(1000);
        $sessionConfiguration = new SessionConfiguration(
            name: 'GTHttpTest' . bin2hex(random_bytes(3)),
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
            $first = $http->kernel()->handle($requests->createServerRequest('GET', '/'));
            self::assertSame('1', (string) $first->getBody());
            $setCookie = $first->getHeader('Set-Cookie');
            self::assertCount(1, $setCookie);
            self::assertStringContainsString('; Secure', $setCookie[0]);
            self::assertStringContainsString('; HttpOnly', $setCookie[0]);
            self::assertStringContainsString('; SameSite=Strict', $setCookie[0]);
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

            $logout = $http->kernel()->handle($requests->createServerRequest('POST', '/logout')->withCookieParams([
                $sessionConfiguration->name => $sessionId,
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
