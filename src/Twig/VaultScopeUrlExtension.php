<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Twig;

use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Twig side of {@see VaultScopeUrlGenerator} (2.7): `nowo_vault_scope_path(routes, key, scope, params = {})` is the
 * URL of a scope page on its host mount (`scopes.routes`), else on the `/scopes/{scope}` route. Stateless.
 */
final class VaultScopeUrlExtension extends AbstractExtension
{
    /**
     * Keeps the scope URL generator.
     */
    public function __construct(private readonly VaultScopeUrlGenerator $scopeUrls)
    {
    }

    /**
     * @return list<TwigFunction>
     */
    public function getFunctions(): array
    {
        return [new TwigFunction('nowo_vault_scope_path', $this->scopePath(...))];
    }

    /**
     * @param array<string, array{path: string, name: string}> $routes
     * @param array<string, int|string|null> $parameters
     */
    public function scopePath(array $routes, string $key, string $scope, array $parameters = []): string
    {
        return $this->scopeUrls->generate($routes, $key, $scope, $parameters);
    }
}
