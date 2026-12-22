<?php

declare(strict_types=1);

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
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;

$autoload = is_file(dirname(__DIR__, 2) . '/vendor/autoload.php')
    ? dirname(__DIR__, 2) . '/vendor/autoload.php'
    : dirname(__DIR__, 4) . '/autoload.php';
require $autoload;
if (!class_exists(HttpServiceProvider::class)) {
    fwrite(STDERR, "This example needs gouveatech/http: composer require gouveatech/http\n");
    exit(64);
}

$demoSavePath = sys_get_temp_dir();
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_save_path($demoSavePath);
}
if (!is_dir($demoSavePath) || !is_writable($demoSavePath) || session_save_path() !== $demoSavePath) {
    throw new RuntimeException('The isolated demo session directory is unavailable.');
}

$configuration = new SessionConfiguration();
$application = new Application();
$container = $application->container();
$http = new HttpServiceProvider(
    configureRoutes: static function (Router $router, Container $container): void {
        $responses = $container->get(ResponseFactory::class);
        if (!$responses instanceof ResponseFactory) {
            throw new RuntimeException('The HTTP response factory is unavailable.');
        }
        $router->get('/', static function (ServerRequestInterface $request) use ($responses) {
            $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
            if (!$session instanceof SessionManagerInterface) {
                return $responses->text('Session middleware is missing.', 500);
            }

            $visits = $session->get('visits', 0);
            $visits = is_int($visits) ? $visits + 1 : 1;
            $session->set('visits', $visits);

            return $responses->text('Session visit ' . $visits);
        });
        $router->post('/cleanup', static function (ServerRequestInterface $request) use ($responses) {
            $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
            if (!$session instanceof SessionManagerInterface) {
                return $responses->text('Session middleware is missing.', 500);
            }

            $session->invalidate();

            return $responses->text('Session cleaned.');
        });
    },
    middleware: [new SessionMiddleware($container)],
);

$application->registerProvider(new SessionServiceProvider($configuration));
$application->registerProvider($http);
$application->boot();

try {
    $requests = $container->get(ServerRequestFactoryInterface::class);
    if (!$requests instanceof ServerRequestFactoryInterface) {
        throw new RuntimeException('The PSR-17 server request factory is unavailable.');
    }
    $first = $http->kernel()->handle($requests->createServerRequest('GET', '/'));
    $cookieHeader = $first->getHeader('Set-Cookie')[0] ?? '';
    if (preg_match('/\A' . preg_quote($configuration->name, '/') . '=([A-Za-z0-9%,-]+);/', $cookieHeader, $match) !== 1) {
        throw new RuntimeException(sprintf(
            'The session cookie was not returned (HTTP %d, Set-Cookie headers: %d).',
            $first->getStatusCode(),
            count($first->getHeader('Set-Cookie')),
        ));
    }
    $sessionId = SessionIdValidator::fromCookieValue($match[1]);
    if ($sessionId === null) {
        throw new RuntimeException('The session cookie identifier was invalid.');
    }

    $secondRequest = $requests->createServerRequest('GET', '/')->withCookieParams([
        $configuration->name => $sessionId,
    ]);
    $second = $http->kernel()->handle($secondRequest);
    if ($first->getStatusCode() !== 200
        || $second->getStatusCode() !== 200
        || (string) $first->getBody() !== 'Session visit 1'
        || (string) $second->getBody() !== 'Session visit 2'
    ) {
        throw new RuntimeException('The session HTTP integration did not preserve the expected counter.');
    }

    $cleanup = $http->kernel()->handle($requests->createServerRequest('POST', '/cleanup')->withCookieParams([
        $configuration->name => $sessionId,
    ]));
    if ($cleanup->getStatusCode() !== 200
        || (string) $cleanup->getBody() !== 'Session cleaned.'
        || !str_contains(implode(';', $cleanup->getHeader('Set-Cookie')), 'Max-Age=0')
    ) {
        throw new RuntimeException('The HTTP integration did not invalidate the demo session.');
    }

    fwrite(STDOUT, "Session HTTP integration passed: visit 1, visit 2, then invalidation.\n");
} finally {
    $application->shutdown();
}
