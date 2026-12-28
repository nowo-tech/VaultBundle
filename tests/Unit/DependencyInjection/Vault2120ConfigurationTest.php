<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\DependencyInjection;

use Nowo\VaultBundle\DependencyInjection\Configuration;
use Nowo\VaultBundle\DependencyInjection\RuntimeConfiguration;
use Nowo\VaultBundle\DependencyInjection\VaultExtension;
use Nowo\VaultBundle\Tests\Support\SodiumVaultPayloadCryptographerTestKey;
use Nowo\VaultBundle\Ui\VaultPages;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.12.0 (VA-ITEM-DIALOG): `web_ui.item_form_dialog` (bool shorthand, view requires enabled, size enum) and the
 * `web_ui.templates.item_form_dialog` page id.
 */
final class Vault2120ConfigurationTest extends TestCase
{
    public function testDefaultsKeepTheItemFormAPage(): void
    {
        $config = $this->process([]);
        self::assertSame(['enabled' => false, 'view' => false, 'size' => 'lg'], $config['web_ui']['item_form_dialog']);
        self::assertSame(['enabled' => false, 'view' => false, 'size' => 'lg'], $this->load([])->getParameter('nowo_vault.web_ui.item_form_dialog'));
        self::assertSame('@NowoVaultBundle/vault/_item_form_dialog.html.twig', VaultPages::TEMPLATES['item_form_dialog']);
        self::assertSame('@NowoVaultBundle/vault/_item_form_dialog.html.twig', RuntimeConfiguration::extractBaseline($config)['templates']['item_form_dialog']);
    }

    public function testABoolIsTheShorthandForEnabled(): void
    {
        self::assertSame(['enabled' => true, 'view' => false, 'size' => 'lg'], $this->process(['web_ui' => ['item_form_dialog' => true]])['web_ui']['item_form_dialog']);
        self::assertSame(['enabled' => false, 'view' => false, 'size' => 'lg'], $this->process(['web_ui' => ['item_form_dialog' => false]])['web_ui']['item_form_dialog']);
        self::assertSame(['enabled' => true, 'view' => true, 'size' => 'md'], $this->process(['web_ui' => ['item_form_dialog' => ['enabled' => true, 'view' => true, 'size' => 'md']]])['web_ui']['item_form_dialog']);
    }

    public function testViewRequiresEnabled(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('item_form_dialog.view requires item_form_dialog.enabled: true');
        $this->process(['web_ui' => ['item_form_dialog' => ['view' => true]]]);
    }

    public function testSizeIsMdOrLg(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->process(['web_ui' => ['item_form_dialog' => ['enabled' => true, 'size' => 'xl']]]);
    }

    public function testTheDialogTemplateCanBeOverridden(): void
    {
        $config = $this->process(['web_ui' => ['templates' => ['item_form_dialog' => 'vault/_my_dialog.html.twig']]]);
        self::assertSame('vault/_my_dialog.html.twig', $config['web_ui']['templates']['item_form_dialog']);
        self::assertSame('vault/_my_dialog.html.twig', RuntimeConfiguration::extractBaseline($config)['templates']['item_form_dialog']);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, mixed>
     */
    private function process(array $config): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [[
            'user_class'     => 'App\\Entity\\User',
            'encryption_key' => SodiumVaultPayloadCryptographerTestKey::VALID,
        ] + $config]);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new VaultExtension())->load([['user_class' => 'App\\Entity\\User', 'encryption_key' => SodiumVaultPayloadCryptographerTestKey::VALID] + $config], $container);

        return $container;
    }
}
