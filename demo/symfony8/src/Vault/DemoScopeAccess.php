<?php

declare(strict_types=1);

namespace App\Vault;

use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Security\VaultScopeAccessProviderInterface;
use Nowo\VaultBundle\ValueObject\VaultUserRef;

/**
 * Demo scope membership (2.7 scope layout demo): every signed-in demo user administers the one demo project vault
 * (scope `project-1`: create, catalogue, health). A real host asks its own project membership here.
 */
final class DemoScopeAccess implements VaultScopeAccessProviderInterface
{
    public function scopeAccessOf(VaultUserRef $user, string $scope): ?VaultScopeAccess
    {
        return $scope === DemoProjectScopeRoutes::SCOPE ? new VaultScopeAccess(VaultPermission::Admin, catalogue: true, health: true, create: true) : null;
    }
}
