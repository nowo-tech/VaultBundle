<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.12.0 (ZRK-L2) test kernel: the {@see ItemDialogKernel} with the project mount's list route constrained to https
 * (config/routes_https_mount.php), so the URL generated after a save on the mount is absolute and cross-origin for an
 * http request. Own cache directory.
 */
final class HttpsMountDialogKernel extends ItemDialogKernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $loader->load(static fn (ContainerBuilder $container): ContainerBuilder => $container->loadFromExtension('framework', ['router' => ['resource' => '%kernel.project_dir%/config/routes_https_mount.php', 'type' => 'php']]));
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/item_dialog_https_mount_' . $this->environment;
    }
}
