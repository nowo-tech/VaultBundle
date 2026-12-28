<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App;

use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.12.0 test kernel (VA-ITEM-DIALOG): the ScopeMountsKernel (scope vaults on a host mount, page-actions header, health)
 * plus `web_ui.item_form_dialog: {enabled: true, view: true}`. Own cache directory.
 */
class ItemDialogKernel extends ScopeMountsKernel
{
    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        parent::registerContainerConfiguration($loader);
        $requestHeader = $this->dialogRequestHeader();
        $loader->load(static function (ContainerBuilder $container) use ($requestHeader): void {
            $container->loadFromExtension('nowo_vault', ['web_ui' => ['item_form_dialog' => ['enabled' => true, 'view' => true]]]);
            if ($requestHeader !== null) {
                $container->loadFromExtension('nowo_ui_kit', ['remote_dialog' => ['request_header' => $requestHeader, 'redirect_header' => 'X-Beacon-Redirect', 'location_header' => 'X-Beacon-Dialog-Location']]);
            }
        });
    }

    /**
     * The dialog request header of the kernel (null = UiKit's `X-Nowo-Dialog`).
     */
    protected function dialogRequestHeader(): ?string
    {
        return null;
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/item_dialog_' . ($this->dialogRequestHeader() ?? 'default') . '_' . $this->environment;
    }
}
