<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ClientApi;

use LogicException;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientPrincipalResolverInterface;
use Nowo\VaultBundle\DependencyInjection\Compiler\ClientApiPortsPass;
use Nowo\VaultBundle\DependencyInjection\Configuration;
use Nowo\VaultBundle\Tests\App\ClientApi\ClientApiHost;
use Nowo\VaultBundle\Tests\Support\SodiumVaultPayloadCryptographerTestKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;

/**
 * 2.10.0: a switch of `client_api` without what it needs fails the build.
 */
final class ClientApiConfigurationTest extends TestCase
{
    #[Test]
    public function everythingIsOffByDefault(): void
    {
        self::assertSame([
            'principal_resolver'       => null, 'context_policy' => null, 'context_header' => 'X-Vault-Context', 'token_revoker' => null, 'recent_check' => null,
            'recent_check_max_age'     => 600, 'reveal' => false, 'item_limits' => ['read' => ['hour' => 20, 'day' => 60]],
            'secret_access_rate_limit' => ['enabled' => false, 'max_requests' => 60, 'window_seconds' => 60],
            'budgets'                  => ['invalid_token' => 60, 'token' => 120, 'cache_pool' => 'cache.app'],
        ], $this->process([]));
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refused(): iterable
    {
        $on = ['principal_resolver' => 'a', 'context_policy' => 'b'];
        yield 'no context policy' => [['principal_resolver' => 'a'], 'context_policy'];
        yield 'reveal alone' => [['reveal' => true], 'principal_resolver'];
        yield 'policy alone' => [['context_policy' => 'b'], 'principal_resolver'];
        yield 'reveal without a check' => [$on + ['reveal' => true], 'recent_check'];
        yield 'too long' => [$on + ['recent_check_max_age' => 1801], '1800'];
        yield 'too short' => [$on + ['recent_check_max_age' => 59], '60'];
        yield 'limit off' => [$on + ['item_limits' => ['read' => ['hour' => 0]]], 'item_limits'];
        yield 'reserved header' => [$on + ['context_header' => 'authorization'], 'context_header'];
        yield 'bad header' => [$on + ['context_header' => 'X Org'], 'context_header'];
        yield 'a later switch' => [$on + ['writes' => true], 'writes'];
        yield 'client budget alone' => [['secret_access_rate_limit' => ['enabled' => true]], 'principal_resolver'];
        yield 'client budget empty' => [$on + ['secret_access_rate_limit' => ['enabled' => true, 'max_requests' => 0]], 'max_requests'];
        yield 'client budget window too long' => [$on + ['secret_access_rate_limit' => ['enabled' => true, 'window_seconds' => 3601]], 'window_seconds'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[Test]
    #[DataProvider('refused')]
    public function whatCannotWorkIsRefused(array $config, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);
        $this->process($config);
    }

    #[Test]
    public function thePortsAreChecked(): void
    {
        $pass      = new ClientApiPortsPass();
        $container = new ContainerBuilder();
        $pass->process($container);
        $container->register('good', ClientApiHost::class);
        $container->register(ClientApiHost::class);
        $container->setAlias('alias', 'good');
        $container->setDefinition('factory', (new Definition(stdClass::class))->setFactory('anything'));
        $container->register('wrong', stdClass::class);
        $container->register('missing class', 'No\\Such\\Class');
        $try = static function (string $id) use ($pass, $container): string {
            $container->setParameter(ClientApiPortsPass::PARAMETER, ['principal_resolver' => [$id, VaultClientPrincipalResolverInterface::class]]);
            try {
                $pass->process($container);
            } catch (LogicException $exception) {
                return $exception->getMessage();
            }

            return '';
        };
        foreach (['good', 'alias', 'factory', ClientApiHost::class] as $id) {
            self::assertSame('', $try($id), $id);
        }
        self::assertStringContainsString('does not exist', $try('nothing'));
        self::assertStringContainsString('must implement', $try('wrong'));
        self::assertStringContainsString('must implement', $try('missing class'));
    }

    /**
     * @param array<string, mixed> $clientApi
     *
     * @return array<string, mixed>
     */
    private function process(array $clientApi): array
    {
        return (new Processor())->processConfiguration(new Configuration(), [['user_class' => 'App\\User', 'encryption_key' => SodiumVaultPayloadCryptographerTestKey::VALID, 'client_api' => $clientApi]])['client_api'];
    }
}
