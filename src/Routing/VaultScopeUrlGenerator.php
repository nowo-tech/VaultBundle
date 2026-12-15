<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Routing;

use LogicException;
use Psr\Container\ContainerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

use function array_filter;
use function array_keys;
use function array_map;
use function in_array;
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
        // 2.7 (spec item 3): the item pages keep the scope context. `{itemId}` (not `{id}`: that is the host's own
        // placeholder, e.g. the project id); VaultScopeMountListener hands it to the controller as `id`.
        'item_view' => ['/items/{itemId}', 'item_view'],
        'item_edit' => ['/items/{itemId}/edit', 'item_edit'],
    ];

    /** Mounted keys of the item pages: their fallback routes (`/items/{id}`) carry no scope. */
    public const ITEM_ROUTES = ['item_view', 'item_edit'];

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
        if (in_array($key, self::ITEM_ROUTES, true)) {
            return $this->generateItem($routes, $key, $scope, $parameters, $referenceType);
        }
        [$name, $routeParameters] = $this->route($routes, $key, $scope);

        return $this->urlGenerator->generate($name, $routeParameters + array_filter($parameters, static fn (string|int|null $v): bool => $v !== null && $v !== ''), $referenceType);
    }

    /**
     * URL of an item page (`item_view`, `item_edit`) of a scope item: on the mount that serves the scope (`id` becomes
     * the route's `itemId`), else on the item's own route, which carries no scope (the item decides its scope, never
     * the URL).
     *
     * @param array<string, array{path: string, name: string}> $routes
     * @param array<string, int|string|null> $parameters
     */
    private function generateItem(array $routes, string $key, string $scope, array $parameters, int $referenceType): string
    {
        $parameters = array_filter($parameters, static fn (string|int|null $v): bool => $v !== null && $v !== '');
        $mount      = $this->mountFor($scope);
        if ($mount === null) {
            return $this->urlGenerator->generate($routes[$key]['name'] ?? throw new LogicException(sprintf('Unknown vault scope route "%s".', $key)), $parameters, $referenceType);
        }

        if (isset($parameters['id'])) {
            $parameters['itemId'] = $parameters['id'];
            unset($parameters['id']);
        }

        return $this->urlGenerator->generate($this->mountRouteName($mount[0], $key), $mount[1] + $parameters, $referenceType);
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
