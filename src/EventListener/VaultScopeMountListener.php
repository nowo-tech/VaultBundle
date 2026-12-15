<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\EventListener;

use Nowo\VaultBundle\Port\VaultAccessCheckerGate;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Core\User\UserInterface;

use function is_int;
use function is_scalar;
use function preg_match;
use function preg_match_all;

/**
 * Mounted scope routes (2.7, `nowo_vault.scopes.routes`): turns the mount's prefix placeholders into the `scope`
 * argument of the scope controller through the host resolver, after routing and the firewall (kernel.controller) and
 * before the arguments are resolved. A refused mapping, or a key that is not a valid scope key, is answered like a
 * non-member (ZKK-L1): without a user, or without vault access, an AccessDeniedException (the firewall entry point
 * applies); otherwise `security.deny_status` (404 or 403), so an unknown id and a non-member look the same. The
 * controller then checks membership exactly as on the `/scopes/{scope}` routes. Stateless: safe in worker mode.
 */
final readonly class VaultScopeMountListener
{
    /**
     * Keeps the scope URL generator (it holds the mounts and their resolvers).
     */
    public function __construct(
        private VaultScopeUrlGenerator $scopeUrls,
        private VaultAccessCheckerGate $accessChecker,
        private ?TokenStorageInterface $tokenStorage = null,
        private int $denyStatus = Response::HTTP_FORBIDDEN,
    ) {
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
            $user = $this->tokenStorage?->getToken()?->getUser();
            if (!$user instanceof UserInterface || !$this->accessChecker->canAccess($user)) {
                throw new AccessDeniedException();
            }

            throw $this->denyStatus === Response::HTTP_NOT_FOUND ? new NotFoundHttpException('Vault scope not found.') : new AccessDeniedException();
        }

        $request->attributes->set('scope', $scope);
        // The item pages (`/items/{itemId}`): the controller argument is `id`, which the host prefix may also use.
        if ($request->attributes->has('itemId')) {
            $request->attributes->set('id', $request->attributes->get('itemId'));
        }
    }
}
