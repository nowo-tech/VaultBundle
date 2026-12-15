<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Controller;

use LogicException;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Ui\VaultPageFactory;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Page view-model factory of the vault controllers (REQ-UI-003): the injected service, or — for a controller built by
 * hand — a factory on the router of its container. 2.7: the same for the scope URL generator (without mounts on a
 * hand-built controller).
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Controller\AbstractController
 */
trait VaultPagesTrait
{
    private function pages(): VaultPageFactory
    {
        return $this->pageFactory ?? new VaultPageFactory($this->vaultRouter());
    }

    /**
     * 2.7: the injected scope URL generator, or one on the router (no host mount: the `/scopes/{scope}` routes).
     */
    private function scopeUrlGenerator(?VaultScopeUrlGenerator $scopeUrls): VaultScopeUrlGenerator
    {
        return $scopeUrls ?? new VaultScopeUrlGenerator($this->vaultRouter());
    }

    private function vaultRouter(): UrlGeneratorInterface
    {
        $router = $this->container->get('router');
        if (!$router instanceof UrlGeneratorInterface) {
            throw new LogicException('The vault controllers need the router (or a VaultPageFactory) to build their pages.');
        }

        return $router;
    }
}
