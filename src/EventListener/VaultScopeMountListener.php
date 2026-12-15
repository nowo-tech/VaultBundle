<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\EventListener;

use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

use function is_int;
use function is_scalar;
use function preg_match;
use function preg_match_all;

/**
 * Mounted scope routes (2.7, `nowo_vault.scopes.routes`): turns the mount's prefix placeholders into the `scope`
 * argument of the scope controller through the host resolver, after routing and the firewall (kernel.controller) and
 * before the arguments are resolved. A refused mapping, or a key that is not a valid scope key, answers 404; the
 * controller then checks membership exactly as on the `/scopes/{scope}` routes. Stateless: safe in worker mode.
 */
final readonly class VaultScopeMountListener
{
    /**
     * Keeps the scope URL generator (it holds the mounts and their resolvers).
     */
    public function __construct(private VaultScopeUrlGenerator $scopeUrls)
    {
    }

    /**
     * Sets the `scope` request attribute of a mounted scope route.
     */
    public function onKernelController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $mount   = $request->attributes->get(VaultScopeUrlGenerator::MOUNT_ATTRIBUTE);
        if (!is_int($mount)) {
            return;
        }

        $prefix = $this->scopeUrls->mounts()[$mount]['prefix'] ?? '';
        preg_match_all('/\{([A-Za-z_][A-Za-z0-9_]*)\}/', $prefix, $matches);
        $parameters = [];
        foreach ($matches[1] as $name) {
            $value             = $request->attributes->get($name);
            $parameters[$name] = is_scalar($value) ? (string) $value : '';
        }

        $scope = $this->scopeUrls->scopeFor($mount, $parameters);
        if ($scope === null || preg_match('/^' . VaultOwner::SCOPE_REQUIREMENT . '$/D', $scope) !== 1) {
            throw new NotFoundHttpException('Vault scope not found.');
        }

        $request->attributes->set('scope', $scope);
    }
}
