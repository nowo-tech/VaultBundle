<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ValueObject;

use InvalidArgumentException;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Nowo\VaultBundle\ValueObject\VaultUserRef;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function str_repeat;

final class VaultClientOriginTest extends TestCase
{
    #[Test]
    public function aValidOriginKeepsItsIds(): void
    {
        $origin = new VaultClientOrigin('a' . str_repeat('b', 31), str_repeat('t', 128), 'org:1', 'r-1');
        $call   = new VaultClientCall(VaultUserRef::ofId('u-1'), $origin);

        self::assertSame(['org:1', 'r-1', 'u-1'], [$call->origin->contextKey, $origin->requestId, $call->actor->id]);
    }

    /**
     * @return iterable<string, array{string, string, string, string, string}>
     */
    public static function invalid(): iterable
    {
        foreach (['web', 'extension', '', 'Desktop', '1desktop', "desktop\n", 'a' . str_repeat('b', 32)] as $channel) {
            yield 'channel ' . $channel => [$channel, 't', 'c', 'r', 'channel'];
        }
        foreach (['empty' => '', 'blank' => '  ', 'long' => str_repeat('x', 129), 'line break' => "MARKER\n", 'control' => "MARKER\x07", 'line separator' => "a\u{2028}b", 'not UTF-8' => "\xFF"] as $case => $value) {
            yield 'token id ' . $case => ['desktop', $value, 'c', 'r', 'tokenId'];
            yield 'context ' . $case => ['desktop', 't', $value, 'r', 'contextKey'];
            yield 'request id ' . $case => ['desktop', 't', 'c', $value, 'requestId'];
        }
    }

    #[Test]
    #[DataProvider('invalid')]
    public function anInvalidMemberIsRefusedByNameOnly(string $channel, string $tokenId, string $contextKey, string $requestId, string $member): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^Invalid vault client origin: ' . $member . '\.$/D');

        new VaultClientOrigin($channel, $tokenId, $contextKey, $requestId);
    }
}
