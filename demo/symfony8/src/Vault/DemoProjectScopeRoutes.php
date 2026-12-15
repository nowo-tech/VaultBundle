<?php

declare(strict_types=1);

namespace App\Vault;

use Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface;

/**
 * Demo host mount (2.7 `nowo_vault.scopes.routes`): `/projects/{id}/vault` ↔ scope `project-<id>`, for the one demo
 * project. A pure mapping: membership stays with {@see DemoScopeAccess}.
 */
final class DemoProjectScopeRoutes implements VaultScopeRouteResolverInterface
{
    public const SCOPE = 'project-1';

    public function scopeFor(array $parameters): ?string
    {
        return ($parameters['id'] ?? null) === '1' ? self::SCOPE : null;
    }

    public function parametersFor(string $scope): ?array
    {
        return $scope === self::SCOPE ? ['id' => 1] : null;
    }
}
