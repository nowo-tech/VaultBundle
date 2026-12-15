<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\Routing;

use Nowo\VaultBundle\Routing\VaultScopeRouteResolverInterface;

use function ctype_digit;
use function preg_match;

/**
 * 2.7 mount resolver of the ScopeMountsKernel: `/projects/{id}/vault` ↔ scope `project-<id>`; project 0 is refused
 * (an unknown project), and project 13 maps to an invalid scope key (the bundle must answer 404).
 */
final class TestProjectScopeRoutes implements VaultScopeRouteResolverInterface
{
    public function scopeFor(array $parameters): ?string
    {
        $id = $parameters['id'] ?? '';
        if (!ctype_digit($id) || $id === '0') {
            return null;
        }

        return $id === '13' ? 'Not A Scope' : 'project-' . $id;
    }

    public function parametersFor(string $scope): ?array
    {
        return preg_match('/^project-(\d+)$/', $scope, $m) === 1 ? ['id' => (int) $m[1]] : null;
    }
}
