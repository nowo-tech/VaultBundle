<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\DependencyInjection;

use LogicException;
use Nowo\VaultBundle\DependencyInjection\Configuration;
use Nowo\VaultBundle\DependencyInjection\VaultExtension;
use Nowo\VaultBundle\EventListener\VaultScopeMountListener;
use Nowo\VaultBundle\Routing\VaultScopeUrlGenerator;
use Nowo\VaultBundle\Tests\Support\SodiumVaultPayloadCryptographerTestKey;
use Nowo\VaultBundle\Ui\VaultPages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * 2.7 (Beacon VA-SCOPE-LAYOUT): `scopes.routes` / `scopes.fallback_redirect` and the four `web_ui` scope options.
 */
final class Vault270ConfigurationTest extends TestCase
{
    private const MOUNT = ['prefix' => '/projects/{id}/vault', 'name_prefix' => 'project_vault', 'resolver' => 'app.project_scope_routes', 'requirements' => ['id' => '\d+']];

    public function testDefaultsKeepThe26Behaviour(): void
    {
        $config = $this->process([]);
        self::assertSame([], $config['scopes']['routes']);
        self::assertFalse($config['scopes']['fallback_redirect']);
        self::assertNull($config['web_ui']['scope_context_template']);
        self::assertTrue($config['web_ui']['scope_page_header']);
        self::assertFalse($config['web_ui']['scope_list_toolbar']);
        self::assertNull($config['web_ui']['empty_note_template']);

        $container = $this->load([]);
        self::assertSame([], $container->getParameter('nowo_vault.scopes.routes'));
        self::assertFalse($container->getParameter('nowo_vault.scopes.fallback_redirect'));
        self::assertTrue($container->getParameter('nowo_vault.web_ui.scope_page_header'));
        self::assertFalse($container->getParameter('nowo_vault.web_ui.scope_list_toolbar'));
        self::assertNull($container->getParameter('nowo_vault.web_ui.scope_context_template'));
        self::assertNull($container->getParameter('nowo_vault.web_ui.empty_note_template'));
        self::assertFalse($container->getDefinition(VaultScopeMountListener::class)->hasTag('kernel.event_listener'), 'No mount: no listener.');
    }

    public function testMountsWireTheGeneratorTheLocatorAndTheListener(): void
    {
        $container = $this->load([
            'scopes' => ['enabled' => true, 'access_resolver' => 'app.scope_access', 'routes' => [self::MOUNT], 'fallback_redirect' => true],
            'web_ui' => ['scope_context_template' => 'vault/_owner.html.twig', 'scope_page_header' => false, 'scope_list_toolbar' => true, 'empty_note_template' => 'vault/_note.html.twig'],
        ]);

        self::assertSame([self::MOUNT], $container->getParameter('nowo_vault.scopes.routes'));
        self::assertTrue($container->getParameter('nowo_vault.scopes.fallback_redirect'));
        self::assertSame('vault/_owner.html.twig', $container->getParameter('nowo_vault.web_ui.scope_context_template'));
        self::assertFalse($container->getParameter('nowo_vault.web_ui.scope_page_header'));
        self::assertTrue($container->getParameter('nowo_vault.web_ui.scope_list_toolbar'));
        self::assertSame('vault/_note.html.twig', $container->getParameter('nowo_vault.web_ui.empty_note_template'));
        $generator = $container->getDefinition(VaultScopeUrlGenerator::class);
        self::assertSame([self::MOUNT], $generator->getArgument('$mounts'));
        self::assertNotNull($generator->getArgument('$resolvers'));
        self::assertSame([['event' => 'kernel.controller', 'method' => 'onKernelController', 'priority' => 64]], $container->getDefinition(VaultScopeMountListener::class)->getTag('kernel.event_listener'));
    }

    public function testFallbackRedirectNeedsAMount(): void
    {
        $container = $this->load(['scopes' => ['enabled' => true, 'access_resolver' => 'app.scope_access', 'fallback_redirect' => true]]);

        self::assertFalse($container->getParameter('nowo_vault.scopes.fallback_redirect'));
    }

    public function testMountsNeedScopesEnabled(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('scopes.routes requires nowo_vault.scopes.enabled');
        $this->load(['scopes' => ['routes' => [self::MOUNT]]]);
    }

    /**
     * @param array<string, mixed> $mount
     */
    #[DataProvider('invalidMounts')]
    public function testInvalidMountsAreRefused(array $mount, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process(['scopes' => ['routes' => [$mount + self::MOUNT]]]);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function invalidMounts(): iterable
    {
        yield 'relative prefix' => [['prefix' => 'projects/{id}/vault'], 'prefix must be an absolute path'];
        yield 'trailing slash' => [['prefix' => '/projects/{id}/vault/'], 'prefix must be an absolute path'];
        yield 'partial placeholder' => [['prefix' => '/projects/p{id}'], 'prefix must be an absolute path'];
        yield 'scope placeholder' => [['prefix' => '/x/{scope}'], 'must not use {scope}, {type} or {itemId}'];
        yield 'type placeholder' => [['prefix' => '/x/{type}'], 'must not use {scope}, {type} or {itemId}'];
        yield 'item id placeholder' => [['prefix' => '/x/{itemId}'], 'must not use {scope}, {type} or {itemId}'];
        yield 'routing attribute placeholder' => [['prefix' => '/x/{_controller}'], 'starting with a letter'];
        yield 'format placeholder' => [['prefix' => '/x/{_format}'], 'starting with a letter'];
        yield 'name prefix' => [['name_prefix' => '1-bad'], 'name_prefix must match'];
    }

    public function testNamePrefixCollidingWithABundleRouteIsRefused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('name_prefix "nowo_vault" collides with the bundle route "nowo_vault_items"');
        $this->load(['scopes' => ['enabled' => true, 'access_resolver' => 'app.scope_access', 'routes' => [['name_prefix' => 'nowo_vault'] + self::MOUNT]]]);
    }

    public function testShareSecretRouteIsWiredIntoThePages(): void
    {
        $container = $this->load(['web_ui' => ['share_secret_route' => 'app_share_secret']]);

        self::assertSame('app_share_secret', $container->getParameter('nowo_vault.web_ui.share_secret_route'));
        self::assertSame('%nowo_vault.web_ui.share_secret_route%', $container->getDefinition(VaultPages::class)->getArgument('$shareSecretRoute'));
    }

    public function testDuplicateNamePrefixesAreRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('every mount needs its own name_prefix');
        $this->process(['scopes' => ['routes' => [self::MOUNT, ['prefix' => '/orgs/{id}/vault'] + self::MOUNT]]]);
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
