<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Routing;

/**
 * Host mount of the scope pages (2.7, `nowo_vault.scopes.routes.*.resolver`): maps the parameters of a mounted route
 * (`/projects/{id}/vault` → `['id' => '42']`) to a scope key and a scope key back to those parameters.
 *
 * It is a mapping, not an access check: membership and permissions stay with `scopes.access_resolver`, which the
 * bundle asks on every request after the mapping. Both methods run on every scope URL the bundle generates and on
 * every mounted request, so keep them cheap and stateless (worker mode: no per-request memo).
 */
interface VaultScopeRouteResolverInterface
{
    /**
     * The scope key of a mounted request, or null to refuse it (the bundle answers 404, as for an unknown scope).
     *
     * @param array<string, string> $parameters the prefix placeholders of the mount (e.g. `id`), as matched
     */
    public function scopeFor(array $parameters): ?string;

    /**
     * The prefix placeholders of the mount for a scope key, or null when this mount does not serve that scope (the
     * next mount is asked, then the `/scopes/{scope}` fallback route is used).
     *
     * @return array<string, int|string>|null
     */
    public function parametersFor(string $scope): ?array;
}
