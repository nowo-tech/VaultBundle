<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use Symfony\Component\Config\Loader\Loader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * The routes of the client API (2.10.0), at `/api/vault/v1`. The application imports them once:
 *
 *     # config/routes/nowo_vault_client_api.yaml
 *     nowo_vault_client_api:
 *         resource: .
 *         type: nowo_vault_client_api
 *
 * Without a principal resolver the import gives no route at all. Stateless.
 */
final class VaultClientApiRouteLoader extends Loader
{
    /** The routing type of the import. */
    public const TYPE = 'nowo_vault_client_api';

    public const PATH_PREFIX = '/api/vault/v1';

    public const NAME_PREFIX = 'nowo_vault_client_api_';

    /**
     * Name => [method, path, controller action]. An id is any path segment: the controller answers a malformed one like an
     * unknown one.
     *
     * @var array<string, array{0: string, 1: string, 2: string}>
     */
    public const ROUTES = [
        'me'      => ['GET', '/me', 'me'],
        'vaults'  => ['GET', '/vaults', 'vaults'],
        'items'   => ['GET', '/items', 'items'],
        'item'    => ['GET', '/items/{id}', 'item'],
        'reveal'  => ['POST', '/items/{id}/reveal', 'reveal'],
        'folders' => ['GET', '/folders', 'folders'],
        'tags'    => ['GET', '/tags', 'tags'],
        'logout'  => ['POST', '/logout', 'logout'],
    ];

    public function __construct(private readonly bool $enabled)
    {
        parent::__construct();
    }

    public function load(mixed $resource, ?string $type = null): RouteCollection
    {
        $routes = new RouteCollection();
        if (!$this->enabled) {
            return $routes;
        }

        foreach (self::ROUTES as $name => [$method, $path, $action]) {
            $routes->add(self::NAME_PREFIX . $name, new Route(
                self::PATH_PREFIX . $path,
                ['_controller' => VaultClientApiController::class . '::' . $action, '_format' => 'json'],
                methods: [$method],
            ));
        }

        return $routes;
    }

    public function supports(mixed $resource, ?string $type = null): bool
    {
        return $type === self::TYPE;
    }
}
