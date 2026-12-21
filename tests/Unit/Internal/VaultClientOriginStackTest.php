<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Internal;

use Nowo\VaultBundle\DependencyInjection\VaultExtension;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Tests\Support\SodiumVaultPayloadCryptographerTestKey;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Contracts\Service\ResetInterface;

/**
 * 2.9.0: the origin of the running client call never outlives the call (FrankenPHP worker mode, no kernel reset).
 */
final class VaultClientOriginStackTest extends TestCase
{
    #[Test]
    public function aNestedCallGivesBackTheOuterOrigin(): void
    {
        $stack = new VaultClientOriginStack();
        $outer = new VaultClientOrigin('desktop', 't-1', 'c-1', 'r-1');
        $inner = new VaultClientOrigin('mobile', 't-2', 'c-2', 'r-2');

        self::assertNull($stack->current());
        self::assertSame('result', $stack->run($outer, static function () use ($stack, $outer, $inner): string {
            self::assertSame($outer, $stack->current());
            $stack->run($inner, static fn () => self::assertSame($inner, $stack->current()));
            self::assertSame($outer, $stack->current());

            return 'result';
        }));
        self::assertNull($stack->current());
    }

    #[Test]
    public function anExceptionLeavesNothingBehind(): void
    {
        $stack = new VaultClientOriginStack();
        $outer = new VaultClientOrigin('desktop', 't-1', 'c-1', 'r-1');
        $fails = static fn (): never => throw new RuntimeException('listener');

        $stack->run($outer, static function () use ($stack, $outer, $fails): void {
            try {
                $stack->run(new VaultClientOrigin('mobile', 't-2', 'c-2', 'r-2'), $fails);
            } catch (RuntimeException) {
                self::assertSame($outer, $stack->current());
            }
        });

        try {
            $stack->run($outer, $fails);
            self::fail('The exception leaves the call.');
        } catch (RuntimeException) {
            self::assertNull($stack->current());
        }
    }

    #[Test]
    public function nothingButTheEndOfTheCallEmptiesTheStack(): void
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.environment', 'test');
        $container->setParameter('kernel.bundles', ['SecurityBundle' => SecurityBundle::class]);
        (new VaultExtension())->load([['user_class' => 'App\\Entity\\User', 'encryption_key' => SodiumVaultPayloadCryptographerTestKey::VALID]], $container);

        self::assertNotInstanceOf(ResetInterface::class, new VaultClientOriginStack());
        self::assertFalse($container->getDefinition(VaultClientOriginStack::class)->hasTag('kernel.reset'));
    }
}
