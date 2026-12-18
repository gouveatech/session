<?php

declare(strict_types=1);

namespace GouveaTech\Session\Http;

use GouveaTech\Core\Container\Container;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\Support\SessionIdValidator;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Throwable;

/** Lazily opens a scoped session and publishes it on the PSR-7 request. */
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
            throw new SessionStateException('Session services are not registered.');
        }

        $requestedId = $request->getCookieParams()[$configuration->name] ?? null;
        $requestedId = is_string($requestedId) ? SessionIdValidator::fromCookieValue($requestedId) : null;
        $session = new LazySessionManager($manager, $requestedId);
        try {
            $response = $handler->handle($request->withAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE, $session));
            if (!$session->wasStarted()) {
                return $response;
            }

            $response = $this->protectCachePolicy($response);
            if ($session->isInvalidated()) {
                $cookie = $this->expiredCookie($configuration);
            } else {
                $sessionId = $session->responseIdentifier();
                if ($sessionId === null) {
                    throw new SessionStateException('The response session identifier is unavailable.');
                }
                $cookie = $this->sessionCookie($configuration, $sessionId);
            }

            return $this->replaceSessionCookie($response, $configuration->name, $cookie);
        } catch (Throwable $failure) {
            try {
                $session->abort();
            } catch (Throwable $abortFailure) {
                throw new SessionStorageException(
                    'Session changes could not be discarded safely.',
                    0,
                    $abortFailure,
                    $failure,
                );
            }

            throw $failure;
        } finally {
            $session->finishRequest();
        }
    }

    private function protectCachePolicy(ResponseInterface $response): ResponseInterface
    {
        $directives = [];
        foreach ($response->getHeader('Cache-Control') as $header) {
            foreach ($this->splitCacheDirectives($header) as $directive) {
                $directive = trim($directive);
                if ($directive === '') {
                    continue;
                }
                $parts = explode('=', $directive, 2);
                $normalizedName = strtolower(trim($parts[0]));
                $value = $parts[1] ?? null;
                if ($normalizedName === 'public' || $normalizedName === 'immutable') {
                    continue;
                }
                if (($normalizedName === 'max-age' || $normalizedName === 's-maxage')
                    && is_string($value)
                    && preg_match('/\A\s*"?([0-9]+)"?\s*\z/D', $value, $match) === 1
                    && (int) $match[1] > 0
                ) {
                    continue;
                }

                $directives[] = $directive;
            }
        }

        foreach (['private', 'no-store'] as $required) {
            $present = false;
            foreach ($directives as $directive) {
                if (strtolower(trim($directive)) === $required) {
                    $present = true;
                    break;
                }
            }
            if (!$present) {
                $directives[] = $required;
            }
        }

        $response = $response->withoutHeader('Cache-Control')->withHeader('Cache-Control', implode(', ', $directives));
        $varyValues = $response->getHeader('Vary');
        $vary = [];
        foreach ($varyValues as $value) {
            foreach (explode(',', $value) as $field) {
                $field = trim($field);
                if ($field === '*') {
                    return $response->withoutHeader('Vary')->withHeader('Vary', $varyValues);
                }
                if ($field !== '') {
                    $vary[strtolower($field)] ??= $field;
                }
            }
        }
        $vary['cookie'] ??= 'Cookie';

        return $response->withoutHeader('Vary')->withHeader('Vary', implode(', ', array_values($vary)));
    }

    /** @return list<string> */
    private function splitCacheDirectives(string $header): array
    {
        $directives = [];
        $length = strlen($header);
        $start = 0;
        $quoted = false;
        $escaped = false;
        for ($index = 0; $index < $length; $index++) {
            $character = $header[$index];
            if ($escaped) {
                $escaped = false;
                continue;
            }
            if ($quoted && $character === '\\') {
                $escaped = true;
                continue;
            }
            if ($character === '"') {
                $quoted = !$quoted;
            } elseif ($character === ',' && !$quoted) {
                $directives[] = substr($header, $start, $index - $start);
                $start = $index + 1;
            }
        }
        $directives[] = substr($header, $start);

        return $directives;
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
