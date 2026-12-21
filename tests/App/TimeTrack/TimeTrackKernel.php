<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App\TimeTrack;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\TimeTrackBundle\Service\ClientAuthService;
use Nowo\TimeTrackBundle\TimeTrackBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Nowo\VaultBundle\Service\VaultItemCommandsInterface;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\VaultBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function dirname;

use const PHP_VERSION_ID;

/**
 * The vault and the real TimeTrackBundle in one application, wired with the example of docs/USAGE.md (2.10.0, audit
 * ZOK-M1).
 */
final class TimeTrackKernel extends BaseKernel
{
    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        // Before the container: a cached one builds the class too.
        DocumentedExample::load($this->getProjectDir() . '/var/documented');
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new DoctrineBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new TwigExtraBundle();
        yield new NowoUiKitBundle();
        yield new NowoFormKitBundle();
        yield new TimeTrackBundle();
        yield new VaultBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        foreach (['framework', 'translation', 'twig'] as $file) {
            $loader->load($this->getProjectDir() . '/config/packages/' . $file . '.yaml');
        }
        $loader->load(static function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['router' => ['resource' => '%kernel.project_dir%/config/routes_client_api.yaml', 'type' => 'yaml']]);
            $container->loadFromExtension('doctrine', [
                'dbal' => ['url' => 'sqlite:///%kernel.cache_dir%/time_track.db'],
                'orm'  => [
                    'naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware',
                    'auto_mapping'    => true,
                    'mappings'        => ['TestUser' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/Entity', 'prefix' => 'Nowo\\VaultBundle\\Tests\\App\\Entity', 'is_bundle' => false]],
                ] + (PHP_VERSION_ID >= 80400 ? ['enable_native_lazy_objects' => true] : []),
            ]);
            $container->loadFromExtension('security', [
                'password_hashers' => [PasswordAuthenticatedUserInterface::class => ['algorithm' => 'auto', 'cost' => 4]],
                'providers'        => ['app' => ['entity' => ['class' => User::class, 'property' => 'email']]],
                'firewalls'        => ['vault_client_api' => ['pattern' => '^/api/vault/v1', 'security' => false], 'main' => ['lazy' => true, 'provider' => 'app']],
            ]);
            $container->loadFromExtension('nowo_time_track', [
                'user_class' => User::class,
                'clients'    => ['enabled' => true, 'user_provider' => 'security.user.provider.concrete.app'],
                'client_api' => [
                    'credential_issuer' => TimeTrackModules::class,
                    'capabilities'      => ['provider' => TimeTrackModules::class],
                    'context'           => ['policy' => TimeTrackModules::class],
                    'device_flow'       => ['enabled' => true, 'scope_families' => DocumentedExample::scopeFamilies() + ['chat' => ['label' => 'Chat', 'scopes' => ['chat:read' => 'Read']]]],
                ],
            ]);
            $container->loadFromExtension('nowo_vault', [
                'user_class'     => User::class,
                'encryption_key' => '%env(VAULT_ENCRYPTION_KEY)%',
                'client_api'     => ['principal_resolver' => DocumentedExample::RESOLVER, 'context_policy' => TimeTrackHost::class, 'recent_check' => TimeTrackHost::class, 'token_revoker' => TimeTrackHost::class, 'reveal' => true],
            ]);
            foreach ([Documented\PublicIds::class, DocumentedExample::RESOLVER, TimeTrackHost::class, TimeTrackModules::class] as $class) {
                $container->register($class, $class)->setAutowired(true)->setPublic(true);
            }
            $container->setAlias('test.items', VaultItemCommandsInterface::class)->setPublic(true);
            $container->setAlias('test.tokens', ClientAuthService::class)->setPublic(true);
        });
    }

    public function getProjectDir(): string
    {
        return dirname(__DIR__);
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/time_track_' . $this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/var/log';
    }
}
