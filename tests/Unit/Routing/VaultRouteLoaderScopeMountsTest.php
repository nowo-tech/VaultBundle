<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Routing;

use Nowo\VaultBundle\Config\VaultRuntimeConfigProvider;
use Nowo\VaultBundle\Controller\VaultManageController;
use Nowo\VaultBundle\Controller\VaultScopeController;
use Nowo\VaultBundle\Repository\VaultSettingsRepositoryInterface;
use Nowo\VaultBundle\Routing\VaultRouteLoader;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Tests\Support\VaultRuntimeConfigFactory;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * 2.7 `scopes.routes`: the scope pages of enabled features mounted again under each host prefix.
 */
final class VaultRouteLoaderScopeMountsTest extends TestCase
{
    public function testMountsTheEnabledScopePagesUnderEveryPrefix(): void
    {
        $loader = new VaultRouteLoader(
            $this->provider(),
            false,
            false,
            [],
            true,
            ['scope_items', 'scope_item_new', 'scope_folder_create', 'health'],
            true,
            [
                ['prefix' => '/projects/{id}/vault', 'name_prefix' => 'project_vault', 'resolver' => 'r', 'requirements' => ['id' => '\d+']],
                ['prefix' => '/organizations/{uuid}/vault', 'name_prefix' => 'org_vault', 'resolver' => 'r', 'requirements' => []],
            ],
        );
        $collection = $loader->load('.', 'nowo_vault');

        $items = $collection->get('project_vault_items');
        self::assertNotNull($items);
        self::assertSame('/projects/{id}/vault', $items->getPath());
        self::assertSame(['GET'], $items->getMethods());
        self::assertSame(['id' => '\d+'], $items->getRequirements());
        self::assertSame(VaultScopeController::class . '::items', $items->getDefault('_controller'));
        self::assertSame(0, $items->getDefault(VaultScopeUrlGenerator::MOUNT_ATTRIBUTE));

        $new = $collection->get('org_vault_item_new');
        self::assertNotNull($new);
        self::assertSame('/organizations/{uuid}/vault/items/new/{type}', $new->getPath());
        self::assertSame(['type' => '[a-z_]+'], $new->getRequirements());
        self::assertSame(['GET', 'POST'], $new->getMethods());
        self::assertSame(1, $new->getDefault(VaultScopeUrlGenerator::MOUNT_ATTRIBUTE));

        self::assertSame(['POST'], $collection->get('project_vault_folder_create')?->getMethods());
        self::assertSame('/projects/{id}/vault/health', $collection->get('project_vault_health')?->getPath());
        self::assertNull($collection->get('project_vault_catalogue'), 'catalogue.enabled is off.');
        self::assertNotNull($collection->get('nowo_vault_scope_items'), 'The fallback route stays.');
    }

    public function testMountsTheItemViewAndEditPagesWithTheirOwnIdPlaceholder(): void
    {
        $loader = new VaultRouteLoader($this->provider(), false, false, [], true, ['scope_items'], true, [
            ['prefix' => '/projects/{id}/vault', 'name_prefix' => 'project_vault', 'resolver' => 'r', 'requirements' => ['id' => '\d+']],
        ]);
        $collection = $loader->load('.', 'nowo_vault');

        $view = $collection->get('project_vault_item_view');
        self::assertNotNull($view);
        self::assertSame('/projects/{id}/vault/items/{itemId}', $view->getPath());
        self::assertSame(['GET'], $view->getMethods());
        self::assertSame(['id' => '\d+', 'itemId' => VaultRouteLoader::UUID_REQUIREMENT], $view->getRequirements());
        self::assertSame(VaultManageController::class . '::viewItem', $view->getDefault('_controller'));
        self::assertSame(0, $view->getDefault(VaultScopeUrlGenerator::MOUNT_ATTRIBUTE));
        $edit = $collection->get('project_vault_item_edit');
        self::assertSame('/projects/{id}/vault/items/{itemId}/edit', $edit?->getPath());
        self::assertSame(['GET', 'POST'], $edit->getMethods());
        self::assertNull($collection->get('project_vault_item_trash'), 'Only view and edit are mounted.');
        self::assertSame('/tools/vault/items/{id}', $collection->get('nowo_vault_item_view')?->getPath(), 'The fallback item route stays.');
    }

    public function testNoMountWithoutScopePages(): void
    {
        $loader = new VaultRouteLoader($this->provider(), false, false, [], true, [], true, [
            ['prefix' => '/projects/{id}/vault', 'name_prefix' => 'project_vault', 'resolver' => 'r', 'requirements' => []],
        ]);

        self::assertNull($loader->load('.', 'nowo_vault')->get('project_vault_items'));
    }

    private function provider(): VaultRuntimeConfigProvider
    {
        return new VaultRuntimeConfigProvider(VaultRuntimeConfigFactory::baseline(), false, $this->createStub(VaultSettingsRepositoryInterface::class), new ArrayAdapter());
    }
}
