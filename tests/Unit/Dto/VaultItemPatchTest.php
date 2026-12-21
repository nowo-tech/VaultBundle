<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Dto;

use LogicException;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function serialize;
use function strlen;
use function unserialize;
use function var_dump;
use function var_export;

final class VaultItemPatchTest extends TestCase
{
    #[Test]
    public function absentIsNotNull(): void
    {
        $none = VaultItemPatch::none();
        self::assertSame([null, [], false, null, null], [$none->title(), $none->fields(), $none->hasFolder(), $none->folderId(), $none->tagNames()]);

        $out = $none->withFolder(null);
        self::assertSame([true, null], [$out->hasFolder(), $out->folderId()]);
        self::assertFalse($none->hasFolder(), 'immutable');

        $all = $none->withTitle('T')->withFields(['note' => null])->withFolder('f-1')->withTags(['x' => 'a'])->withTitle('T2');
        self::assertSame(['T2', ['note' => null], 'f-1', ['a']], [$all->title(), $all->fields(), $all->folderId(), $all->tagNames()]);
        self::assertSame([], $none->withTags([])->tagNames());
    }

    #[Test]
    public function noDumpShowsAValue(): void
    {
        $patch = VaultItemPatch::none()->withTitle('MARKER')->withFields(['password' => 'MARKER'])->withTags(['MARKER']);
        ob_start();
        var_dump($patch, (array) $patch);
        $dump = ob_get_clean() . print_r($patch, true) . var_export($patch, true) . json_encode($patch)
            . (new CliDumper())->dump((new VarCloner())->cloneVar($patch), true);

        self::assertStringNotContainsString('MARKER', $dump);
        self::assertTrue((new ReflectionMethod($patch, '__clone'))->isPrivate());
    }

    #[Test]
    public function itCannotBeSerialized(): void
    {
        try {
            serialize(VaultItemPatch::none());
            self::fail('Serialized.');
        } catch (LogicException) {
        }
        $this->expectException(LogicException::class);
        unserialize('O:' . strlen(VaultItemPatch::class) . ':"' . VaultItemPatch::class . '":0:{}');
    }
}
