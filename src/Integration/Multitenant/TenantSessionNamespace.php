<?php

declare(strict_types=1);

namespace GouveaTech\Session\Integration\Multitenant;

use Closure;
use GouveaTech\Multitenant\TenantScope;
use GouveaTech\Session\Exception\SessionStateException;
use GouveaTech\Session\Storage\Distributed\SessionNamespace;

/**
 * Builds the session namespace from the tenant active in a gouveatech/multitenant TenantScope (optional
 * dependency). The resolver is called when the session starts, inside the request's execution scope, so
 * each request (and each Fiber) uses the tenant resolved for it. Without a tenant it fails closed unless
 * tenant-less sessions are explicitly allowed.
 */
final class TenantSessionNamespace
{
    private function __construct()
    {
    }

    /** @return Closure(): SessionNamespace */
    public static function resolver(TenantScope $scope, string $application, bool $allowWithoutTenant = false): Closure
    {
        $base = new SessionNamespace($application);

        return static function () use ($scope, $base, $allowWithoutTenant): SessionNamespace {
            $context = $scope->current();
            if ($context === null) {
                if (!$allowWithoutTenant) {
                    throw new SessionStateException('A tenant context is required to open the session.');
                }

                return $base;
            }

            $tenant = $context->tenantId()->canonicalValue();
            if (strlen($tenant) > 128) {
                $tenant = 'sha256:' . hash('sha256', $tenant);
            }

            return $base->withTenant($tenant);
        };
    }
}
