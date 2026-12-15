<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Routing;

use Nowo\VaultBundle\Config\VaultRuntimeConfigProvider;
use Nowo\VaultBundle\Controller\VaultBrowserExtensionController;
use Nowo\VaultBundle\Controller\VaultExportController;
use Nowo\VaultBundle\Controller\VaultManageController;
use Nowo\VaultBundle\Controller\VaultRevealController;
use Nowo\VaultBundle\Controller\VaultRuntimeConfigController;
use Nowo\VaultBundle\Controller\VaultScopeController;
use Nowo\VaultBundle\EventListener\VaultScopeMountListener;
use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Attribute\Route as RouteAttribute;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

use function in_array;

/**
 * Builds the bundle routes from the controllers' #[Route] attributes (REQ-SF-004).
 *
 * Each attribute declares the HTTP methods, requirements and the default path / name of one action, and carries the
 * configuration key in the {@see self::ROUTE_KEY_OPTION} option. The loader keeps the public configuration contract:
 * the path and name of every route come from `nowo_vault.routes.<key>` / `nowo_vault.browser_extension.routes.<key>`
 * (runtime config when enabled) and `web_ui.path_prefix` (formerly `route_prefix`) is prepended, exactly as before the attributes existed.
 * 2.7: the scope pages are mounted again under each `scopes.routes` host prefix ({@see self::addScopeMountRoutes()}).
 */
final class VaultRouteLoader extends Loader
{
    /** Route option carrying the `routes.<key>` configuration key of an action. */
    public const ROUTE_KEY_OPTION = 'nowo_vault_route';

    /** Requirement shared by every `{id}` / `{grantId}` placeholder (UUID). */
    public const UUID_REQUIREMENT = '[0-9a-f-]{36}';

    /**
     * Route keys added in 1.16.0, registered only when the bundle extension enables them: the scope pages
     * (`scopes.enabled`), the catalogue (`catalogue.enabled` with scopes), the health report (`health.enabled` with scopes), the attachment download (always, with the
     * manage UI) and the decrypted personal export (`export.enabled`). A loader built without the list registers the 1.15 route set.
     *
     * @var list<string>
     */
    public const OPTIONAL_ROUTE_KEYS = ['scope_items', 'scope_item_new', 'scope_folder_create', 'catalogue', 'health', 'item_attachment', 'personal_export', 'personal_export_download'];

    /**
     * Share UI routes (1.18.0): not registered with `sharing.enabled: false`, so they answer 404.
     *
     * @var list<string>
     */
    public const SHARING_ROUTE_KEYS = ['item_share', 'item_grant_revoke', 'folder_share', 'folder_grant_revoke'];

    /**
     * Stores the runtime configuration source and the feature flags that decide which controllers are routed.
     *
     * @param array<string, array{path: string, name: string}> $browserExtensionRoutes
     */
    public function __construct(
        private readonly VaultRuntimeConfigProvider $runtimeConfig,
        private readonly bool $configStorageEnabled,
        private readonly bool $browserExtensionEnabled,
        private readonly array $browserExtensionRoutes,
        private readonly bool $webUiEnabled = true,
        /** @var list<string> opt-in route keys of enabled features ({@see self::OPTIONAL_ROUTE_KEYS}) */
        private readonly array $enabledOptionalRouteKeys = [],
        /** `sharing.enabled` (1.18.0): false leaves out {@see self::SHARING_ROUTE_KEYS}. */
        private readonly bool $sharingEnabled = true,
        /**
         * 2.7 `scopes.routes`: host mounts of the scope pages ({@see VaultScopeUrlGenerator::MOUNT_ROUTES}).
         *
         * @var list<array{prefix: string, name_prefix: string, resolver: string, requirements: array<string, string>}>
         */
        private readonly array $scopeMounts = [],
    ) {
    }

    /**
     * Returns the bundle route collection for the `nowo_vault` import type.
     */
    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $config = $this->runtimeConfig->get();
        /** @var array<string, array{path: string, name: string}> $routes */
        $routes      = $config['routes'];
        $routePrefix = (string) $config['route_prefix'];
        $collection  = new RouteCollection();

        // web_ui.enabled: false keeps only the browser-extension API.
        if ($this->webUiEnabled) {
            $this->addControllerRoutes($collection, VaultManageController::class, $routes, $routePrefix);
            $this->addControllerRoutes($collection, VaultScopeController::class, $routes, $routePrefix);
            $this->addScopeMountRoutes($collection, $routes);
            $this->addControllerRoutes($collection, VaultRevealController::class, $routes, $routePrefix);
            $this->addControllerRoutes($collection, VaultExportController::class, $routes, $routePrefix);

            if ($this->configStorageEnabled) {
                $this->addControllerRoutes($collection, VaultRuntimeConfigController::class, $routes, $routePrefix);
            }
        }

        if ($this->browserExtensionEnabled) {
            $this->addControllerRoutes($collection, VaultBrowserExtensionController::class, $this->browserExtensionRoutes, $routePrefix);
        }

        return $collection;
    }

    /**
     * Tells the routing resolver that this loader handles `type: nowo_vault` imports.
     */
    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === 'nowo_vault';
    }

    /**
     * 2.7: the scope pages again under every host mount (`<prefix><suffix>`, named `<name_prefix>_<suffix>`), same
     * controller actions, methods and requirements, plus the mount's own placeholder requirements. The mount index is
     * a route default ({@see VaultScopeUrlGenerator::MOUNT_ATTRIBUTE}); {@see VaultScopeMountListener} resolves it to
     * the `scope` argument. Only the scope routes of enabled features are mounted.
     *
     * @param array<string, array{path: string, name: string}> $configuredRoutes
     */
    private function addScopeMountRoutes(RouteCollection $collection, array $configuredRoutes): void
    {
        if ($this->scopeMounts === []) {
            return;
        }

        // The scope pages live on the scope controller, the item view / edit pages on the manage controller.
        foreach ([VaultScopeController::class, VaultManageController::class] as $controller) {
            $this->addScopeMountControllerRoutes($collection, $controller, $configuredRoutes);
        }
    }

    /**
     * @param class-string $controller
     * @param array<string, array{path: string, name: string}> $configuredRoutes
     */
    private function addScopeMountControllerRoutes(RouteCollection $collection, string $controller, array $configuredRoutes): void
    {
        foreach ((new ReflectionClass($controller))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attribute) {
                $declared = $attribute->newInstance();
                $key      = (string) ($declared->options[self::ROUTE_KEY_OPTION] ?? '');
                if (!isset(VaultScopeUrlGenerator::MOUNT_ROUTES[$key], $configuredRoutes[$key]) || (in_array($key, self::OPTIONAL_ROUTE_KEYS, true) && !in_array($key, $this->enabledOptionalRouteKeys, true))) {
                    continue;
                }

                $requirements = $declared->requirements;
                unset($requirements['scope']);
                if (isset($requirements['id']) && in_array($key, VaultScopeUrlGenerator::ITEM_ROUTES, true)) {
                    // `{itemId}`: the host prefix keeps `{id}` for itself (e.g. the project id).
                    $requirements = ['itemId' => $requirements['id']];
                }
                foreach ($this->scopeMounts as $index => $mount) {
                    $collection->add(
                        $mount['name_prefix'] . '_' . VaultScopeUrlGenerator::MOUNT_ROUTES[$key][1],
                        new Route(
                            $mount['prefix'] . VaultScopeUrlGenerator::MOUNT_ROUTES[$key][0],
                            ['_controller' => $controller . '::' . $method->getName(), VaultScopeUrlGenerator::MOUNT_ATTRIBUTE => $index],
                            $mount['requirements'] + $requirements,
                            [],
                            '',
                            [],
                            $declared->methods,
                        ),
                    );
                }
            }
        }
    }

    /**
     * Adds one route per #[Route]-attributed public action of $controllerClass, with the configured path and name.
     *
     * @param class-string $controllerClass
     * @param array<string, array{path: string, name: string}> $configuredRoutes
     */
    private function addControllerRoutes(
        RouteCollection $collection,
        string $controllerClass,
        array $configuredRoutes,
        string $routePrefix,
    ): void {
        foreach ((new ReflectionClass($controllerClass))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attribute) {
                $declared = $attribute->newInstance();
                $key      = (string) ($declared->options[self::ROUTE_KEY_OPTION] ?? '');
                // Unconfigured keys are skipped, as the pre-attribute loader did for optional routes (the manage keys
                // always exist: the runtime config provider refills them from the YAML defaults).
                if (
                    !isset($configuredRoutes[$key])
                    || (in_array($key, self::OPTIONAL_ROUTE_KEYS, true) && !in_array($key, $this->enabledOptionalRouteKeys, true))
                    || (!$this->sharingEnabled && in_array($key, self::SHARING_ROUTE_KEYS, true))
                ) {
                    continue;
                }

                $collection->add(
                    $configuredRoutes[$key]['name'],
                    new Route(
                        $routePrefix . $configuredRoutes[$key]['path'],
                        ['_controller' => $controllerClass . '::' . $method->getName()],
                        $declared->requirements,
                        [],
                        '',
                        [],
                        $declared->methods,
                    ),
                );
            }
        }
    }
}
