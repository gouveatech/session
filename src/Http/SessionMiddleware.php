<?php

declare(strict_types=1);

namespace GouveaTech\Session\Http;

use GouveaTech\Core\Container\Container;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Support\SessionIdValidator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/** Opens a scoped session and publishes it on the PSR-7 request. */
final class SessionMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Container $container)
    {
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $configuration = $this->container->get(SessionConfiguration::class);
        $manager = $this->container->get(SessionManagerInterface::class);
        if (!$configuration instanceof SessionConfiguration || !$manager instanceof SessionManagerInterface) {
            throw new \GouveaTech\Session\Exception\SessionStateException('Session services are not registered.');
        }

        try {
            $requestedId = $request->getCookieParams()[$configuration->name] ?? null;
            $requestedId = is_string($requestedId) ? SessionIdValidator::fromCookieValue($requestedId) : null;
            $manager->start($requestedId);

            $response = $handler->handle($request->withAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE, $manager));
            $cookie = $manager->isInvalidated()
                ? $this->expiredCookie($configuration)
                : $this->sessionCookie($configuration, $manager->id());

            return $this->replaceSessionCookie($response, $configuration->name, $cookie);
        } finally {
            $manager->close();
        }
    }

    private function sessionCookie(SessionConfiguration $configuration, string $sessionId): string
    {
        $options = $configuration->cookieOptions()->toArray();
        $cookie = $configuration->name . '=' . rawurlencode($sessionId) . '; Path=' . $options['path'];
        if (is_string($options['domain']) && $options['domain'] !== '') {
            $cookie .= '; Domain=' . $options['domain'];
        }
        if ($options['secure']) {
            $cookie .= '; Secure';
        }
        if ($options['httponly']) {
            $cookie .= '; HttpOnly';
        }
        $cookie .= '; SameSite=' . $options['samesite'];

        return $cookie;
    }

    private function expiredCookie(SessionConfiguration $configuration): string
    {
        $options = $configuration->cookieOptions()->toArray();
        $cookie = $configuration->name . '=; Path=' . $options['path'] . '; Expires=Thu, 01 Jan 1970 00:00:00 GMT; Max-Age=0';
        if (is_string($options['domain']) && $options['domain'] !== '') {
            $cookie .= '; Domain=' . $options['domain'];
        }
        if ($options['secure']) {
            $cookie .= '; Secure';
        }
        if ($options['httponly']) {
            $cookie .= '; HttpOnly';
        }
        $cookie .= '; SameSite=' . $options['samesite'];

        return $cookie;
    }

    private function replaceSessionCookie(ResponseInterface $response, string $name, string $cookie): ResponseInterface
    {
        $prefix = strtolower($name) . '=';
        $otherCookies = [];
        foreach ($response->getHeader('Set-Cookie') as $existing) {
            if (!str_starts_with(strtolower(ltrim($existing)), $prefix)) {
                $otherCookies[] = $existing;
            }
        }

        $otherCookies[] = $cookie;

        return $response->withoutHeader('Set-Cookie')->withHeader('Set-Cookie', $otherCookies);
    }
}
