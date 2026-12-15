<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Routing;

use LogicException;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function sprintf;
use function strval;

/**
 * Scope URLs of the vault pages (2.7): the URL of a scope page (`scope_items`, `scope_item_new`, `scope_folder_create`,
 * `catalogue`, `health`) on the first host mount that serves the scope (`nowo_vault.scopes.routes`), else on the
 * `/scopes/{scope}` fallback route. Every link, form action, pager and redirect of the scope pages goes through it.
 *
 * Stateless (readonly, no memo): safe with FrankenPHP worker mode and `kernel.reset` off.
 */
final readonly class VaultScopeUrlGenerator
{
    /** Request attribute (route default) of a mounted scope route: the index of its mount. */
    public const MOUNT_ATTRIBUTE = '_nowo_vault_scope_mount';

    /**
     * Mounted route keys => [path suffix, route name suffix].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const MOUNT_ROUTES = [
        'scope_items'         => ['', 'items'],
        'scope_item_new'      => ['/items/new/{type}', 'item_new'],
        'scope_folder_create' => ['/folders', 'folder_create'],
        'catalogue'           => ['/catalogue', 'catalogue'],
        'health'              => ['/health', 'health'],
    ];

    /**
     * @param list<array{prefix: string, name_prefix: string, resolver: string, requirements: array<string, string>}> $mounts
     * @param ContainerInterface|null $resolvers service locator of the mount resolvers (by service id)
     */
    public function __construct(
        private UrlGeneratorInterface $urlGenerator,
        private array $mounts = [],
        private ?ContainerInterface $resolvers = null,
    ) {
    }

    /**
     * The URL of a scope page; null and empty-string parameters are dropped.
     *
     * @param array<string, array{path: string, name: string}> $routes the resolved `nowo_vault.routes` map
     * @param array<string, int|string|null> $parameters the other route / query parameters (`folder`, `q`, `type`…)
     */
    public function generate(array $routes, string $key, string $scope, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string
    {
        [$name, $routeParameters] = $this->route($routes, $key, $scope);

        return $this->urlGenerator->generate($name, $routeParameters + array_filter($parameters, static fn (string|int|null $v): bool => $v !== null && $v !== ''), $referenceType);
    }

    /**
     * Route name and parameters of a scope page (pagers and redirects take them apart).
     *
     * @param array<string, array{path: string, name: string}> $routes
     *
     * @return array{0: string, 1: array<string, string>}
     */
    public function route(array $routes, string $key, string $scope): array
    {
        $mount = $this->mountFor($scope);
        if ($mount !== null && isset(self::MOUNT_ROUTES[$key])) {
            return [$this->mountRouteName($mount[0], $key), $mount[1]];
        }

        return [$routes[$key]['name'] ?? throw new LogicException(sprintf('Unknown vault scope route "%s".', $key)), ['scope' => $scope]];
    }

    /**
     * The first mount that serves the scope: [mount index, its parameters], or null (fallback route).
     *
     * @return array{0: int, 1: array<string, string>}|null
     */
    public function mountFor(string $scope): ?array
    {
        foreach (array_keys($this->mounts) as $index) {
            $parameters = $this->resolver($index)->parametersFor($scope);
            if ($parameters !== null) {
                return [$index, array_map(strval(...), $parameters)];
            }
        }

        return null;
    }

    /**
     * The scope key of a mounted request, or null when the mount's resolver refuses its parameters.
     *
     * @param array<string, string> $parameters
     */
    public function scopeFor(int $mount, array $parameters): ?string
    {
        return $this->resolver($mount)->scopeFor($parameters);
    }

    /**
     * Route name of a mounted scope page: `<name_prefix>_<suffix>`.
     */
    public function mountRouteName(int $mount, string $key): string
    {
        return $this->mount($mount)['name_prefix'] . '_' . self::MOUNT_ROUTES[$key][1];
    }

    /**
     * @return list<array{prefix: string, name_prefix: string, resolver: string, requirements: array<string, string>}>
     */
    public function mounts(): array
    {
        return $this->mounts;
    }

    /**
     * @return array{prefix: string, name_prefix: string, resolver: string, requirements: array<string, string>}
     */
    private function mount(int $index): array
    {
        return $this->mounts[$index] ?? throw new LogicException(sprintf('Unknown vault scope mount #%d.', $index));
    }

    private function resolver(int $index): VaultScopeRouteResolverInterface
    {
        $id       = $this->mount($index)['resolver'];
        $resolver = $this->resolvers?->get($id);
        if (!$resolver instanceof VaultScopeRouteResolverInterface) {
            throw new LogicException(sprintf('The service "%s" (nowo_vault.scopes.routes) must implement %s.', $id, VaultScopeRouteResolverInterface::class));
        }

        return $resolver;
    }
}
