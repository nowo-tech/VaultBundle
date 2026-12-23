<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\App;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use InvalidArgumentException;
use Nowo\FormKitBundle\NowoFormKitBundle;
use Nowo\UiKitBundle\NowoUiKitBundle;
use Nowo\VaultBundle\DependencyInjection\Compiler\RemovedPortsPass;
use Nowo\VaultBundle\Internal\DeferredVaultEventDispatcher;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Repository\VaultExtensionTokenRepositoryInterface;
use Nowo\VaultBundle\Security\VaultAccessPolicyInterface;
use Nowo\VaultBundle\Security\VaultReauthenticationProviderInterface;
use Nowo\VaultBundle\Security\VaultScopeAccessProviderInterface;
use Nowo\VaultBundle\Security\VaultTeamMembershipProviderInterface;
use Nowo\VaultBundle\Service\VaultAccessCheckInterface;
use Nowo\VaultBundle\Service\VaultCatalogue;
use Nowo\VaultBundle\Service\VaultClientFoldersInterface;
use Nowo\VaultBundle\Service\VaultClientGrantsInterface;
use Nowo\VaultBundle\Service\VaultClientItemsInterface;
use Nowo\VaultBundle\Service\VaultExtensionTokenCommandsInterface;
use Nowo\VaultBundle\Service\VaultFolderCommandsInterface;
use Nowo\VaultBundle\Service\VaultGrantCommandsInterface;
use Nowo\VaultBundle\Service\VaultHealthReportProviderInterface;
use Nowo\VaultBundle\Service\VaultItemCommandsInterface;
use Nowo\VaultBundle\Service\VaultItemQueryInterface;
use Nowo\VaultBundle\Service\VaultPersonalDataEraser;
use Nowo\VaultBundle\Service\VaultPersonalDataEraserInterface;
use Nowo\VaultBundle\Service\VaultPersonalDataExporter;
use Nowo\VaultBundle\Service\VaultPersonalDataExporterInterface;
use Nowo\VaultBundle\Service\VaultTagCommandsInterface;
use Nowo\VaultBundle\Support\VaultUserDirectoryInterface;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\Tests\App\ClientApi\ClientApiHost;
use Nowo\VaultBundle\Tests\App\ClientApi\ContextClientApiHost;
use Nowo\VaultBundle\Tests\App\Clock\StaticTestClock;
use Nowo\VaultBundle\Tests\App\Ddd\DddUser;
use Nowo\VaultBundle\Tests\App\Entity\User;
use Nowo\VaultBundle\Tests\App\EventSubscriber\VaultEventRecorderSubscriber;
use Nowo\VaultBundle\Tests\App\Ports\HostHealthReports;
use Nowo\VaultBundle\Tests\App\Ports\PolicyHostPorts;
use Nowo\VaultBundle\Tests\App\Ports\PortsUserDirectory;
use Nowo\VaultBundle\Tests\App\Ports\PortsUserDirectoryV119;
use Nowo\VaultBundle\Tests\App\Ports\RelationRefsUserDirectory;
use Nowo\VaultBundle\Tests\App\Ports\SwitchablePasswordPolicies;
use Nowo\VaultBundle\Tests\App\Security\TestReauthChecker;
use Nowo\VaultBundle\Tests\App\Worker\NoopServicesResetter;
use Nowo\VaultBundle\Tests\Support\Removed\LegacyAccessChecker;
use Nowo\VaultBundle\VaultBundle;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Twig\Extra\TwigExtraBundle\TwigExtraBundle;

use function array_intersect;
use function array_values;
use function count;
use function explode;
use function in_array;
use function preg_match;
use function substr;
use function ucfirst;

use const PHP_VERSION_ID;

/**
 * Test kernel for the port, private entity manager, XML mapping and worker tests (1.19.0; since 2.0 the private manager
 * and the framework-free ports are the only modes). The environment name selects the variant:
 * `private_{mapping}_{ports}[_worker][_db][_404]`.
 *
 * - `private`: the only persistence since 2.0 (the 1.18 wiring, `legacy`, was removed);
 * - mapping: `relation` (Doctrine user entity, attributes), `relxml` (relation, XML mapping), `id` (id mapping, a plain
 *   PHP security user and its own directory) or `idxml` (id mapping, XML mapping);
 * - ports: `builtin` (role-based checker, no teams, scopes from the host service) or `new` (the host implements the
 *   access, team and scope ports);
 * - `_worker`: the services resetter is replaced by a no-op (FrankenPHP worker mode with the resetter bypassed);
 * - `_db`: the database server of VAULT_TEST_DATABASE_URL instead of a SQLite file;
 * - `_404`: `security.deny_status: 404`;
 * - `_ahc`: `events.after_host_commit: true` (2.1.0, opt-in);
 * - `_api`: the client API with every port and reveal (2.10.0), a clock the tests can move and small item limits;
 *   `_apiread`: the client API without reveal, recent check and token revoker; `_prefixed`: its routes imported with a prefix;
 *   `_apictx` (2.11.0): the context policy answers about colleagues with the context of the request; `_apisecret` (2.11.0):
 *   `client_api.secret_access_rate_limit` on, 3 requests a minute, and both web budgets at 4 a minute;
 * - `_refs`: relation mapping with a user directory that answers references by id only (2.5.0, audit ZCM-L3);
 * - 2.0 removed paths, each of which must fail the build: `_rmchecker` (`security.access_checker` names a class that
 *   still implements the removed access port), `_rmalias` (the application aliases the removed user locator id),
 *   `_rmaccess` / `_rmlocator` / `_rmscope` (application classes that still implement a removed port, registered by
 *   resource discovery with `#[AsDecorator]` / `#[AsAlias]`) and `_pemfalse` (`database.private_entity_manager: false`);
 * - `_compat<mode><port>` (2.0, audit VT200-M1): the application keeps the 1.x wiring of a removed port id with a class
 *   that implements the framework-free twin: `alias` (an alias of the removed id), `def` (a service registered under
 *   the removed id: refused, audit VT200-M2) or `conflict` (an alias of the removed id plus an alias of the twin to another service). Ports:
 *   `access`, `team`, `scope`, `reauth`, `locator`, `health`. The twin is reachable as the public `test.compat`.
 */
final class VariantKernel extends BaseKernel
{
    /**
     * `_compat<mode><port>` variants: port => [removed id, twin, a host class implementing the twin, its service id].
     *
     * @var array<string, array{0: string, 1: class-string, 2: class-string, 3: string}>
     */
    public const COMPAT_PORTS = [
        'access'  => ['Nowo\\VaultBundle\\Security\\VaultAccessCheckerInterface', VaultAccessPolicyInterface::class, PolicyHostPorts::class, 'app.vault_ports'],
        'team'    => ['Nowo\\VaultBundle\\Security\\VaultTeamMembershipResolverInterface', VaultTeamMembershipProviderInterface::class, PolicyHostPorts::class, 'app.vault_ports'],
        'scope'   => ['Nowo\\VaultBundle\\Security\\VaultScopeAccessResolverInterface', VaultScopeAccessProviderInterface::class, PolicyHostPorts::class, 'app.vault_ports'],
        'reauth'  => ['Nowo\\VaultBundle\\Security\\VaultReauthenticationCheckerInterface', VaultReauthenticationProviderInterface::class, TestReauthChecker::class, 'app.compat_service'],
        'locator' => [RemovedPortsPass::USER_LOCATOR, VaultUserDirectoryInterface::class, PortsUserDirectoryV119::class, 'app.compat_service'],
        'health'  => ['Nowo\\VaultBundle\\Service\\VaultHealthReporterInterface', VaultHealthReportProviderInterface::class, HostHealthReports::class, 'app.compat_service'],
    ];

    private string $mapping;

    private string $ports;

    private readonly bool $worker;

    private readonly bool $server;

    private readonly int $denyStatus;

    private readonly bool $afterHostCommit;

    private readonly bool $refsDirectory;

    private readonly bool $passwordPolicy;

    private readonly ?string $clientApi;

    private readonly bool $prefixed;

    private readonly bool $sharedContext;

    private readonly bool $clientSecretBudget;

    private readonly ?string $removed;

    /** @var array{0: string, 1: string}|null [mode, port] of a `_compat<mode><port>` variant */
    private readonly ?array $compat;

    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        $parts = explode('_', $environment);
        if (count($parts) < 3 || $parts[0] !== 'private' || !in_array($parts[1], ['relation', 'relxml', 'id', 'idxml'], true) || !in_array($parts[2], ['builtin', 'new'], true)) {
            throw new InvalidArgumentException('Unknown variant ' . $environment . '.');
        }
        [, $this->mapping, $this->ports] = $parts;
        $this->worker                    = in_array('worker', $parts, true);
        $this->server                    = in_array('db', $parts, true);
        $this->denyStatus                = in_array('404', $parts, true) ? 404 : 403;
        $this->afterHostCommit           = in_array('ahc', $parts, true);
        $this->refsDirectory             = in_array('refs', $parts, true);
        $this->passwordPolicy            = in_array('policy', $parts, true);
        $this->clientApi                 = array_values(array_intersect($parts, ['api', 'apiread']))[0] ?? null;
        $this->prefixed                  = in_array('prefixed', $parts, true);
        $this->sharedContext             = in_array('apictx', $parts, true);
        $this->clientSecretBudget        = in_array('apisecret', $parts, true);
        $removed                         = array_values(array_intersect($parts, ['rmchecker', 'rmalias', 'rmaccess', 'rmlocator', 'rmscope', 'pemfalse']));
        $this->removed                   = $removed[0] ?? null;
        $compat                          = null;
        foreach ($parts as $part) {
            if (preg_match('/^compat(alias|def|conflict)(access|team|scope|reauth|locator|health)$/D', $part, $match) === 1) {
                $compat = [$match[1], $match[2]];
            }
        }
        $this->compat = $compat;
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
        yield new VaultBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        foreach (['framework', 'translation', 'twig'] as $file) {
            $loader->load($this->getProjectDir() . '/config/packages/' . $file . '.yaml');
        }

        if ($this->prefixed) {
            $loader->load(static fn (ContainerBuilder $container): ContainerBuilder => $container->loadFromExtension('framework', ['router' => ['resource' => '%kernel.project_dir%/config/routes_client_api_prefixed.yaml', 'type' => 'yaml']]));
        }

        $byId    = $this->mapping === 'id' || $this->mapping === 'idxml';
        $xml     = $this->mapping === 'relxml' || $this->mapping === 'idxml';
        $ports   = $this->ports;
        $worker  = $this->worker;
        $deny    = $this->denyStatus;
        $removed = $this->removed;
        $compat  = $this->compat;
        $ahc     = $this->afterHostCommit;
        $refs    = $this->refsDirectory;
        $policy  = $this->passwordPolicy;
        $api     = $this->clientApi;
        $ctx     = $this->sharedContext;
        $secret  = $this->clientSecretBudget;
        $url     = $this->server ? '%env(VAULT_TEST_DATABASE_URL)%' : 'sqlite:///%kernel.cache_dir%/variant.db';
        $loader->load(static function (ContainerBuilder $container) use ($byId, $xml, $ports, $worker, $url, $deny, $removed, $compat, $ahc, $refs, $policy, $api, $ctx, $secret): void {
            $orm = ['naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware'] + (PHP_VERSION_ID >= 80400 ? ['enable_native_lazy_objects' => true] : []);
            if (!$byId) {
                $orm['mappings'] = ['TestUser' => ['type' => 'attribute', 'dir' => '%kernel.project_dir%/Entity', 'prefix' => 'Nowo\\VaultBundle\\Tests\\App\\Entity', 'is_bundle' => false]];
            }
            $container->loadFromExtension('doctrine', ['dbal' => ['url' => $url], 'orm' => $orm]);

            $container->loadFromExtension('security', [
                'password_hashers' => [PasswordAuthenticatedUserInterface::class => ['algorithm' => 'auto', 'cost' => 4]],
                'providers'        => $byId
                    ? ['app' => ['id' => PortsUserDirectory::class]]
                    : ['app' => ['entity' => ['class' => User::class, 'property' => 'email']]],
                'firewalls' => ['main' => ['lazy' => true, 'provider' => 'app']],
            ]);

            $vault = [
                'user_class'     => $byId ? DddUser::class : User::class,
                'user_mapping'   => $byId ? 'id' : 'relation',
                'encryption_key' => '%env(VAULT_ENCRYPTION_KEY)%',
                'database'       => ['mapping_type' => $xml ? 'xml' : 'attribute'],
                'security'       => ['deny_status' => $deny, 'allow_unlisted_grantees' => true, 'access_roles' => ['ROLE_USER'], 'create_roles' => ['ROLE_USER'], 'list_roles' => ['ROLE_USER'], 'delete_roles' => ['ROLE_USER']],
                'scopes'         => ['enabled' => true, 'access_resolver' => 'app.vault_ports'],
                'events'         => ['after_host_commit' => $ahc],
            ];
            $container->register('app.vault_ports', PolicyHostPorts::class)->setPublic(true);
            if ($ports !== 'builtin') {
                $vault['security']['access_checker'] = 'app.vault_ports';
                $vault['team_membership_resolver']   = 'app.vault_ports';
            }
            if ($policy) {
                $container->register('app.password_policies', SwitchablePasswordPolicies::class)->setPublic(true);
                $vault['health'] = ['policy_resolver' => 'app.password_policies'];
            }
            if ($api !== null) {
                $container->register('app.client_api', $ctx ? ContextClientApiHost::class : ClientApiHost::class)->setPublic(true);
                $container->register('app.test_clock', StaticTestClock::class)->setPublic(true);
                $container->setAlias(ClockInterface::class, 'app.test_clock')->setPublic(true);
                $vault['client_api'] = ['principal_resolver' => 'app.client_api', 'context_policy' => 'app.client_api', 'context_header' => 'X-Org-Id'];
                if ($api === 'api') {
                    $vault['client_api'] += ['recent_check' => 'app.client_api', 'token_revoker' => 'app.client_api', 'reveal' => true, 'budgets' => ['invalid_token' => 5, 'token' => 5000]];
                    // The limits of the vault itself out of the way of the item limit.
                    $vault['reveal']                               = ['rate_limit' => ['per_user_per_minute' => 5000, 'per_user_per_hour' => 50000, 'per_user_item_field_per_minute' => 200]];
                    $vault['security']['secret_access_rate_limit'] = ['max_requests' => 5000];
                    if ($secret) {
                        $vault['client_api']['secret_access_rate_limit']      = ['enabled' => true, 'max_requests' => 3, 'window_seconds' => 60];
                        $vault['security']['secret_access_rate_limit']        = ['max_requests' => 4];
                        $vault['reveal']['rate_limit']['per_user_per_minute'] = 4;
                    }
                }
            }
            match ($removed) {
                'rmchecker' => $vault['security']['access_checker']         = 'app.legacy_checker',
                'pemfalse'  => $vault['database']['private_entity_manager'] = false,
                default     => null,
            };
            if ($compat !== null) {
                [$id, $twin, $class, $service] = self::COMPAT_PORTS[$compat[1]];
                if ($compat[0] === 'def') {
                    $container->register($id, $class);
                    $service = $id;
                    if ($compat[1] === 'scope') {
                        // The configured resolver is the service under the removed id (one service behind the port).
                        $vault['scopes']['access_resolver'] = $id;
                    }
                } else {
                    if (!$container->hasDefinition($service)) {
                        $container->register($service, $class);
                    }
                    $container->setAlias($id, $service);
                }
                if ($compat[0] === 'conflict') {
                    $container->register('app.compat_other', $class);
                    $container->setAlias($twin, 'app.compat_other');
                }
                $container->setAlias('test.compat', $twin)->setPublic(true);
            }
            $container->loadFromExtension('nowo_vault', $vault);
            if ($removed === 'rmchecker') {
                $container->register('app.legacy_checker', LegacyAccessChecker::class);
            } elseif ($removed === 'rmalias') {
                $container->register('app.host_locator', PortsUserDirectory::class);
                $container->setAlias(RemovedPortsPass::USER_LOCATOR, 'app.host_locator');
            } elseif ($removed !== null && $removed !== 'pemfalse') {
                // Resource discovery of application classes, as config/services.yaml does (autoconfigure reads
                // #[AsAlias] / #[AsDecorator]).
                $directory = ucfirst(substr($removed, 2));
                (new PhpFileLoader($container, new FileLocator(__DIR__)))->registerClasses(
                    (new Definition())->setAutowired(true)->setAutoconfigured(true),
                    'Nowo\\VaultBundle\\Tests\\Support\\Removed\\Discovered\\' . $directory . '\\',
                    __DIR__ . '/../Support/Removed/Discovered/' . $directory . '/*',
                );
            }

            if ($refs && !$byId) {
                $container->register(RelationRefsUserDirectory::class, RelationRefsUserDirectory::class)->setAutowired(true);
                $container->setAlias(VaultUserDirectoryInterface::class, RelationRefsUserDirectory::class);
            }
            if ($byId) {
                $container->register(PortsUserDirectory::class, PortsUserDirectory::class)->setPublic(true);
                $container->register(PortsUserDirectoryV119::class, PortsUserDirectoryV119::class);
                $container->setAlias(VaultUserDirectoryInterface::class, PortsUserDirectoryV119::class);
            }

            if ($worker) {
                // FrankenPHP worker mode with the services resetter bypassed: nothing tagged kernel.reset runs.
                $container->register('services_resetter', NoopServicesResetter::class)->setPublic(true);
            }

            $container->register(VaultEventRecorderSubscriber::class, VaultEventRecorderSubscriber::class)->setAutoconfigured(true);
            $container->setAlias('test.client_origins', VaultClientOriginStack::class)->setPublic(true);
            $container->setAlias('test.deferred_events', DeferredVaultEventDispatcher::class)->setPublic(true);
            $container->setAlias('test.personal_data_exporter', VaultPersonalDataExporter::class)->setPublic(true);
            $container->setAlias('test.personal_data_eraser', VaultPersonalDataEraser::class)->setPublic(true);
            // The 1.19 ports a host calls, reachable by the tests.
            foreach ([
                VaultPersonalDataEraserInterface::class, VaultPersonalDataExporterInterface::class, VaultHealthReportProviderInterface::class,
                // 2.1.0 host ports (ids and VaultUserRef).
                VaultItemCommandsInterface::class, VaultFolderCommandsInterface::class, VaultGrantCommandsInterface::class,
                VaultTagCommandsInterface::class, VaultItemQueryInterface::class, VaultAccessCheckInterface::class,
                // 2.5.0: the token port, the catalogue, and what the tests need to seed tokens.
                VaultExtensionTokenCommandsInterface::class, VaultCatalogue::class, VaultExtensionTokenRepositoryInterface::class,
                VaultUserReferenceResolverInterface::class,
                // 2.9.0: the client services.
                VaultClientItemsInterface::class, VaultClientFoldersInterface::class, VaultClientGrantsInterface::class,
            ] as $port) {
                $container->setAlias('test.port.' . $port, $port)->setPublic(true);
            }
            if ($ports === 'new') {
                $container->setAlias('test.port.' . VaultAccessPolicyInterface::class, VaultAccessPolicyInterface::class)->setPublic(true);
            }
            if ($byId) {
                $container->setAlias('test.port.' . VaultUserDirectoryInterface::class, VaultUserDirectoryInterface::class)->setPublic(true);
            }
        });
    }

    public function getProjectDir(): string
    {
        return __DIR__;
    }

    public function getCacheDir(): string
    {
        return $this->getProjectDir() . '/var/cache/variant_' . $this->environment;
    }

    public function getLogDir(): string
    {
        return $this->getProjectDir() . '/var/log';
    }
}
