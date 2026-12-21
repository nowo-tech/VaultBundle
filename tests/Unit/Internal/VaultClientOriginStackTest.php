<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Internal;

use Nowo\VaultBundle\EventListener\VaultRequestBoundaryListener;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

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
    public function aBoundaryInsideACallEmptiesTheStackForGood(): void
    {
        $stack    = new VaultClientOriginStack();
        $listener = new VaultRequestBoundaryListener([$stack]);
        $origin   = new VaultClientOrigin('desktop', 't-1', 'c-1', 'r-1');

        $stack->run($origin, static function () use ($stack, $listener): void {
            $listener->onBoundary();
            self::assertNull($stack->current());
        });
        self::assertNull($stack->current());
        $stack->run($origin, static fn () => self::assertSame($origin, $stack->current()));
        self::assertNull($stack->current());
    }
}
