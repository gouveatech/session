<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Config;

use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Exception\SessionConfigurationException;
use PHPUnit\Framework\TestCase;

final class SessionConfigurationTest extends TestCase
{
    public function testDefaultsUseSecureCookieAttributesAndBoundedLifetimes(): void
    {
        $configuration = new SessionConfiguration();
        $cookie = $configuration->cookieOptions()->toArray();

        self::assertSame('GOUVEATECHSESSID', $configuration->name);
        self::assertTrue($cookie['secure']);
        self::assertTrue($cookie['httponly']);
        self::assertSame('Lax', $cookie['samesite']);
        self::assertSame(1800, $configuration->idleTimeoutSeconds);
        self::assertSame(43200, $configuration->absoluteLifetimeSeconds);
    }

    public function testSameSiteNoneCannotBeConfiguredWithoutSecureCookie(): void
    {
        $this->expectException(SessionConfigurationException::class);

        new SessionConfiguration(secure: false, sameSite: 'None');
    }

    public function testValidCookieSecurityPrefixesAreSupported(): void
    {
        $hostCookie = new SessionConfiguration(name: '__Host-GOUVEATECHSESSID');
        self::assertSame('__Host-GOUVEATECHSESSID', $hostCookie->name);
        self::assertNull($hostCookie->cookieOptions()->toArray()['domain']);
        self::assertSame('/', $hostCookie->cookieOptions()->toArray()['path']);
        self::assertTrue($hostCookie->cookieOptions()->toArray()['secure']);

        $secureCookie = new SessionConfiguration(name: '__Secure-GOUVEATECHSESSID');
        self::assertTrue($secureCookie->cookieOptions()->toArray()['secure']);
    }

    public function testHostPrefixRejectsInsecureCookies(): void
    {
        $this->expectException(SessionConfigurationException::class);

        new SessionConfiguration(name: '__Host-GOUVEATECHSESSID', secure: false);
    }

    public function testSecurePrefixRejectsInsecureCookies(): void
    {
        $this->expectException(SessionConfigurationException::class);

        new SessionConfiguration(name: '__Secure-GOUVEATECHSESSID', secure: false);
    }

    public function testHostPrefixRequiresRootPathAndNoDomain(): void
    {
        try {
            new SessionConfiguration(name: '__Host-GOUVEATECHSESSID', cookiePath: '/app');
            self::fail('A __Host- cookie with a non-root path was accepted.');
        } catch (SessionConfigurationException $failure) {
            self::assertStringContainsString('prefix requirements', $failure->getMessage());
        }

        $this->expectException(SessionConfigurationException::class);
        new SessionConfiguration(name: '__Host-GOUVEATECHSESSID', cookieDomain: 'example.test');
    }

    public function testInvalidCookieNamesAndExpirationRangesAreRejected(): void
    {
        $thrown = false;
        try {
            new SessionConfiguration(name: 'bad;name');
        } catch (SessionConfigurationException) {
            $thrown = true;
        }
        self::assertTrue($thrown, 'Unsafe cookie name was accepted.');

        $this->expectException(SessionConfigurationException::class);
        new SessionConfiguration(idleTimeoutSeconds: 60, absoluteLifetimeSeconds: 30);
    }
}
