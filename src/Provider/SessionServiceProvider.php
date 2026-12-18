<?php

declare(strict_types=1);

namespace GouveaTech\Session\Provider;

use Closure;
use GouveaTech\Core\Application\Application;
use GouveaTech\Core\Config\ConfigRepository;
use GouveaTech\Core\Container\Container;
use GouveaTech\Core\Container\Lifetime;
use GouveaTech\Core\Provider\ServiceProvider;
use GouveaTech\Session\Clock\SystemClock;
use GouveaTech\Session\Config\SessionConfiguration;
use GouveaTech\Session\Contract\ClockInterface;
use GouveaTech\Session\Contract\SessionManagerInterface;
use GouveaTech\Session\Contract\SessionStoreInterface;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Exception\SessionStorageException;
use GouveaTech\Session\SessionManager;
use GouveaTech\Session\Storage\NativePhpSessionStore;
use GouveaTech\Session\Storage\SessionStoreLifecycleGuard;

/** Registers a fresh session store and manager for each Core execution scope. */
final class SessionServiceProvider implements ServiceProvider
{
    /** @var Closure(): SessionStoreInterface */
    private Closure $storeFactory;
    private ClockInterface $clock;

    /** @param (callable(): SessionStoreInterface)|null $storeFactory */
    public function __construct(
        private readonly SessionConfiguration $configuration = new SessionConfiguration(),
        ?callable $storeFactory = null,
        ?ClockInterface $clock = null,
    ) {
        $this->storeFactory = $storeFactory === null
            ? static fn (): SessionStoreInterface => new NativePhpSessionStore()
            : Closure::fromCallable($storeFactory);
        $this->clock = $clock ?? new SystemClock();
    }

    public function id(): string
    {
        return 'gouveatech.session';
    }

    /** @return list<string> */
    public function dependencies(): array
    {
        return [];
    }

    public function register(Container $container, ConfigRepository $configuration): void
    {
        if ($container->has(SessionConfiguration::class)) {
            throw new SessionStateException('Session configuration is already registered.');
        }
        $container->instance(SessionConfiguration::class, $this->configuration);
        $container->factory(
            SessionStoreInterface::class,
            function (): SessionStoreInterface {
                return new SessionStoreLifecycleGuard(($this->storeFactory)());
            },
            Lifetime::SCOPED,
        );
        $container->factory(
            SessionManagerInterface::class,
            function (Container $container): SessionManagerInterface {
                $store = $container->get(SessionStoreInterface::class);
                if (!$store instanceof SessionStoreInterface) {
                    throw new SessionStorageException('The configured session store is unavailable.');
                }

                return new SessionManager($store, $this->configuration, $this->clock);
            },
            Lifetime::SCOPED,
        );
    }

    public function boot(Application $application): void
    {
    }

    public function shutdown(Application $application): void
    {
    }
}
