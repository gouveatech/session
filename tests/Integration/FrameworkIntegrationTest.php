<?php

declare(strict_types=1);

namespace GouveaTech\Session\Tests\Integration;

use GouveaTech\Authentication\Config\AuthenticationConfiguration;
use GouveaTech\Authentication\Contract\AuthenticatableInterface;
use GouveaTech\Authentication\Contract\AuthenticationContextResolverInterface;
use GouveaTech\Authentication\Contract\AuthenticationRateLimiterInterface;
use GouveaTech\Authentication\Contract\AuthenticationServiceInterface;
use GouveaTech\Authentication\Contract\UserProviderInterface;
use GouveaTech\Authentication\Http\AuthenticationMiddleware;
use GouveaTech\Authentication\Identity\AuthenticatedIdentity;
use GouveaTech\Authentication\Provider\AuthenticationServiceProvider;
use GouveaTech\Authorization\Authorization\AuthorizationManager;
use GouveaTech\Authorization\Authorization\AuthorizationTenantMode;
use GouveaTech\Authorization\Context\AuthorizationContext;
use GouveaTech\Authorization\Context\TenantReference;
use GouveaTech\Authorization\Contract\PermissionAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\RoleAssignmentProviderInterface;
use GouveaTech\Authorization\Contract\TenantMembershipProviderInterface;
use GouveaTech\Authorization\Decision\AuthorizationVote;
use GouveaTech\Authorization\Identity\AuthorizationPrincipal;
use GouveaTech\Authorization\Permission\PermissionName;
use GouveaTech\Authorization\Request\AuthorizationRequest;
use GouveaTech\Authorization\Role\RoleName;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Container\Container;
use GouveaTech\Encryption\Algorithm;
use GouveaTech\Encryption\Cipher;
use GouveaTech\Encryption\EncryptionKey;
use GouveaTech\Encryption\KeyId;
use GouveaTech\Encryption\Keyring;
use GouveaTech\Http\Factory\ResponseFactory;
use GouveaTech\Http\Provider\HttpServiceProvider;
use GouveaTech\Http\Routing\Router;
use GouveaTech\Multitenant\Tenant;
use GouveaTech\Multitenant\TenantContext;
use GouveaTech\Multitenant\TenantId;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Security\Csrf\CsrfProtector;
use GouveaTech\Security\Password\PasswordHasher;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Csrf\SessionCsrfTokenStore;
use GouveaTech\Session\Http\SessionMiddleware;
use GouveaTech\Session\Integration\Multitenant\TenantSessionNamespace;
use GouveaTech\Session\Provider\SessionServiceProvider;
use GouveaTech\Session\Storage\Backend\PdoSessionBackend;
use GouveaTech\Session\Storage\Backend\PdoSessionSchema;
use GouveaTech\Session\Storage\Codec\EncryptedPayloadCodec;
use GouveaTech\Session\Storage\Distributed\DistributedSessionStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

/**
 * Core + HTTP + Session (distributed, encrypted, tenant-namespaced) + Security CSRF + Authentication +
 * Authorization + Multitenant, with synthetic users and a disposable SQLite database.
 */
final class FrameworkIntegrationTest extends TestCase
{
    private const NAME = 'GTPORTAL';

    private string $path = '';
    private PDO $pdo;
    private TenantScope $tenants;
    private RequestHandlerInterface $kernel;
    private Psr17Factory $psr17;
    /** @var list<string> */
    private array $failures = [];

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'gt-session-framework-' . bin2hex(random_bytes(6)) . '.sqlite';
        $this->pdo = new PDO('sqlite:' . $this->path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        foreach (PdoSessionSchema::statements('sqlite') as $statement) {
            $this->pdo->exec($statement);
        }
        $this->tenants = new TenantScope();
        $this->psr17 = new Psr17Factory();
        $this->kernel = $this->bootApplication();
    }

    protected function tearDown(): void
    {
        unset($this->pdo, $this->kernel);
        gc_collect_cycles();
        foreach ([$this->path, $this->path . '-journal'] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    public function testLoginRotatesTheIdentifierAuthorizesPerTenantAndLogoutDestroysTheSession(): void
    {
        [$anonymous, $token] = $this->csrfToken('acme');

        $login = $this->send('acme', 'POST', '/login', $anonymous, ['X-CSRF-Token' => $token]);
        self::assertSame('Login accepted.', (string) $login->getBody());
        $authenticated = $this->cookie($login);
        self::assertNotSame($anonymous, $authenticated, 'login must rotate the session identifier');

        $reports = $this->send('acme', 'GET', '/reports', $authenticated);
        self::assertSame(200, $reports->getStatusCode());
        self::assertSame('reports for alice', (string) $reports->getBody());

        self::assertNotSame(200, $this->send('acme', 'GET', '/reports', $anonymous)->getStatusCode(), 'the pre-login identifier is dead');
        self::assertNotSame(200, $this->send('globex', 'GET', '/reports', $authenticated)->getStatusCode(), 'the session does not exist under another tenant');

        $statement = $this->pdo->query('SELECT payload FROM gt_sessions');
        self::assertNotFalse($statement);
        $raw = $statement->fetchAll(PDO::FETCH_COLUMN);
        self::assertNotEmpty($raw);
        foreach ($raw as $payload) {
            self::assertIsString($payload);
            $decoded = (string) base64_decode($payload, true);
            self::assertStringStartsWith('gte1:', $decoded, 'payloads are encrypted at rest');
            self::assertStringNotContainsString('alice', $decoded);
        }

        $logout = $this->send('acme', 'POST', '/logout', $authenticated, ['X-CSRF-Token' => $token]);
        self::assertSame('Logged out.', (string) $logout->getBody());
        self::assertStringContainsString('Max-Age=0', $logout->getHeaderLine('Set-Cookie'));
        self::assertNotSame(200, $this->send('acme', 'GET', '/reports', $authenticated)->getStatusCode());
    }

    public function testAuthenticatedUserIsDeniedInATenantSheDoesNotBelongTo(): void
    {
        [$anonymous, $token] = $this->csrfToken('globex');
        $login = $this->send('globex', 'POST', '/login', $anonymous, ['X-CSRF-Token' => $token]);
        self::assertSame('Login accepted.', (string) $login->getBody());

        $reports = $this->send('globex', 'GET', '/reports', $this->cookie($login));
        self::assertSame(403, $reports->getStatusCode());
    }

    public function testForgedIdentifiersAndMissingCsrfTokensAreRejected(): void
    {
        $forged = $this->send('acme', 'GET', '/reports', str_repeat('f', 64));
        self::assertNotSame(200, $forged->getStatusCode());

        [$anonymous] = $this->csrfToken('acme');
        $login = $this->send('acme', 'POST', '/login', $anonymous);
        self::assertSame(403, $login->getStatusCode());
        $wrong = $this->send('acme', 'POST', '/login', $anonymous, ['X-CSRF-Token' => str_repeat('A', 43)]);
        self::assertSame(403, $wrong->getStatusCode());
    }

    public function testASessionCannotOpenWithoutATenantContext(): void
    {
        $response = $this->kernel->handle($this->psr17->createServerRequest('GET', 'http://portal.test/csrf'));

        self::assertSame(500, $response->getStatusCode());
        self::assertSame([], $response->getHeader('Set-Cookie'), 'no session cookie is issued');
        self::assertCount(1, $this->failures);
        self::assertStringContainsString('could not be started', $this->failures[0]);
        $count = $this->pdo->query('SELECT COUNT(*) FROM gt_sessions');
        self::assertNotFalse($count);
        self::assertSame(0, (int) $count->fetchColumn());
    }

    /** @return array{0: string, 1: string} */
    private function csrfToken(string $tenant): array
    {
        $response = $this->send($tenant, 'GET', '/csrf', null);
        self::assertSame(200, $response->getStatusCode(), implode("\n", $this->failures));

        return [$this->cookie($response), (string) $response->getBody()];
    }

    /** @param array<string, string> $headers */
    private function send(string $tenant, string $method, string $path, ?string $cookie, array $headers = []): ResponseInterface
    {
        $request = $this->psr17->createServerRequest($method, 'http://portal.test' . $path);
        if ($cookie !== null) {
            $request = $request->withCookieParams([self::NAME => $cookie]);
        }
        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }
        $context = new TenantContext(new Tenant(TenantId::fromText($tenant)));

        return $this->tenants->run($context, fn (): ResponseInterface => $this->kernel->handle($request));
    }

    private function cookie(ResponseInterface $response): string
    {
        foreach ($response->getHeader('Set-Cookie') as $header) {
            if (preg_match('/\A' . self::NAME . '=([0-9a-f]{64});/', $header, $match) === 1) {
                return $match[1];
            }
        }

        throw new RuntimeException('The response carries no session cookie.');
    }

    private function bootApplication(): RequestHandlerInterface
    {
        $configuration = new SessionConfiguration(name: self::NAME);
        $hasher = new PasswordHasher();
        $alice = new IntegrationUser($hasher->hash('synthetic-password-1'));
        $algorithm = Algorithm::XChaCha20Poly1305->isAvailable() ? Algorithm::XChaCha20Poly1305 : Algorithm::Aes256Gcm;
        $codec = new EncryptedPayloadCodec(new Cipher(new Keyring(EncryptionKey::generate(KeyId::fromString('session-1'))), $algorithm));
        $pdo = $this->pdo;
        $resolver = TenantSessionNamespace::resolver($this->tenants, 'portal');
        $tenants = $this->tenants;
        $authorization = new AuthorizationManager(
            new IntegrationRoles(),
            new IntegrationPermissions(),
            AuthorizationTenantMode::STRICT_MULTITENANT,
            new IntegrationMembership(),
        );

        $application = new Application();
        $container = $application->container();
        $container->instance(UserProviderInterface::class, new IntegrationUsers($alice));
        $container->instance(AuthenticationRateLimiterInterface::class, new IntegrationRateLimiter());

        $http = new HttpServiceProvider(
            configureRoutes: static function (Router $router, Container $container) use ($configuration, $authorization, $tenants): void {
                $responses = $container->get(ResponseFactory::class);
                $responseFactory = $container->get(ResponseFactoryInterface::class);
                $streamFactory = $container->get(StreamFactoryInterface::class);
                if (!$responses instanceof ResponseFactory || !$responseFactory instanceof ResponseFactoryInterface || !$streamFactory instanceof StreamFactoryInterface) {
                    throw new RuntimeException('PSR-17 factories are unavailable.');
                }
                $authentication = new AuthenticationMiddleware($container, $responseFactory, $streamFactory, $configuration, new IntegrationContextResolver());
                $session = static function (ServerRequestInterface $request): SessionManagerInterface {
                    $session = $request->getAttribute(SessionManagerInterface::REQUEST_ATTRIBUTE);
                    if (!$session instanceof SessionManagerInterface) {
                        throw new RuntimeException('The request session is unavailable.');
                    }

                    return $session;
                };
                $service = static function () use ($container): AuthenticationServiceInterface {
                    $service = $container->get(AuthenticationServiceInterface::class);
                    if (!$service instanceof AuthenticationServiceInterface) {
                        throw new RuntimeException('Authentication is unavailable.');
                    }

                    return $service;
                };

                $router->get('/csrf', static fn (ServerRequestInterface $request) => $responses->text(
                    (new CsrfProtector(new SessionCsrfTokenStore($session($request))))->issueToken(),
                ));
                $router->post('/login', static function (ServerRequestInterface $request) use ($responses, $session, $service) {
                    if (!(new CsrfProtector(new SessionCsrfTokenStore($session($request))))->verify($request->getHeaderLine('X-CSRF-Token'))) {
                        return $responses->text('Invalid CSRF token.', 403);
                    }
                    $identity = $service()->authenticate('alice@example.test', 'synthetic-password-1', $session($request));

                    return $responses->text($identity === null ? 'Login rejected.' : 'Login accepted.');
                });
                $router->get('/reports', static function (ServerRequestInterface $request) use ($responses, $authorization, $tenants) {
                    $identity = $request->getAttribute(AuthenticatedIdentity::REQUEST_ATTRIBUTE);
                    if (!$identity instanceof AuthenticatedIdentity) {
                        return $responses->text('Unauthenticated.', 401);
                    }
                    $tenant = TenantReference::fromMultitenantId($tenants->requireCurrent()->tenantId());
                    $decision = $authorization->decide(new AuthorizationRequest(
                        AuthorizationPrincipal::fromAuthenticatedIdentity($identity),
                        new PermissionName('reports.read'),
                        new AuthorizationContext($tenant),
                    ));

                    return $decision->isGranted()
                        ? $responses->text('reports for ' . $identity->identifier)
                        : $responses->text('Forbidden.', 403);
                })->middleware($authentication);
                $router->post('/logout', static function (ServerRequestInterface $request) use ($responses, $session, $service) {
                    if (!(new CsrfProtector(new SessionCsrfTokenStore($session($request))))->verify($request->getHeaderLine('X-CSRF-Token'))) {
                        return $responses->text('Invalid CSRF token.', 403);
                    }
                    $service()->logout($session($request));

                    return $responses->text('Logged out.');
                })->middleware($authentication);
            },
            middleware: [new SessionMiddleware($container)],
            reporter: function (\Throwable $failure): void {
                $chain = [];
                for ($current = $failure; $current !== null; $current = $current->getPrevious()) {
                    $chain[] = $current::class . ': ' . $current->getMessage();
                }
                $this->failures[] = implode(' <- ', $chain);
            },
        );

        $application->registerProvider(new SessionServiceProvider(
            $configuration,
            static fn (): DistributedSessionStore => new DistributedSessionStore(new PdoSessionBackend($pdo), $resolver, codec: $codec),
        ));
        $application->registerProvider(new AuthenticationServiceProvider(new AuthenticationConfiguration(str_repeat('synthetic-key-', 3))));
        $application->registerProvider($http);
        $application->boot();

        return $http->kernel();
    }
}

final class IntegrationUser implements AuthenticatableInterface
{
    public function __construct(private readonly string $hash)
    {
    }

    public function authenticationSubject(): string
    {
        return 'user';
    }

    public function authenticationIdentifier(): string
    {
        return 'alice';
    }

    public function authenticationContext(): string
    {
        return 'default';
    }

    public function authenticationPasswordHash(): string
    {
        return $this->hash;
    }

    public function authenticationVersion(): string
    {
        return '1';
    }

    public function authenticationEnabled(): bool
    {
        return true;
    }
}

final class IntegrationUsers implements UserProviderInterface
{
    public function __construct(private readonly IntegrationUser $user)
    {
    }

    public function retrieveByCredentials(#[\SensitiveParameter] string $identifier, string $context): ?AuthenticatableInterface
    {
        return $identifier === 'alice@example.test' && $context === 'default' ? $this->user : null;
    }

    public function retrieveByIdentity(AuthenticatedIdentity $identity): ?AuthenticatableInterface
    {
        return $identity->matches($this->user) ? $this->user : null;
    }

    public function updatePasswordHash(AuthenticatableInterface $user, #[\SensitiveParameter] string $passwordHash, #[\SensitiveParameter] string $expectedVersion): bool
    {
        return false;
    }

    public function replacePassword(AuthenticatableInterface $user, #[\SensitiveParameter] string $passwordHash, #[\SensitiveParameter] string $expectedVersion): bool
    {
        return false;
    }
}

final class IntegrationRateLimiter implements AuthenticationRateLimiterInterface
{
    public function acquire(#[\SensitiveParameter] string $bucket): bool
    {
        return true;
    }

    public function reset(#[\SensitiveParameter] string $bucket): void
    {
    }
}

final class IntegrationContextResolver implements AuthenticationContextResolverInterface
{
    public function resolveContext(ServerRequestInterface $request): string
    {
        return 'default';
    }
}

final class IntegrationRoles implements RoleAssignmentProviderInterface
{
    public function rolesFor(AuthorizationPrincipal $principal, AuthorizationContext $context): iterable
    {
        return $principal->identifier === 'alice' ? [new RoleName('analyst')] : [];
    }
}

final class IntegrationPermissions implements PermissionAssignmentProviderInterface
{
    public function directVotesFor(AuthorizationPrincipal $principal, PermissionName $permission, AuthorizationContext $context): iterable
    {
        return [];
    }

    public function roleVotesFor(RoleName $role, AuthorizationPrincipal $principal, PermissionName $permission, AuthorizationContext $context): iterable
    {
        return $role->value === 'analyst' && $permission->value === 'reports.read' ? [AuthorizationVote::GRANT] : [];
    }
}

final class IntegrationMembership implements TenantMembershipProviderInterface
{
    public function belongsTo(AuthorizationPrincipal $principal, TenantReference $tenant): bool
    {
        return $principal->identifier === 'alice' && $tenant->equals(TenantReference::fromMultitenantId(TenantId::fromText('acme')));
    }
}
