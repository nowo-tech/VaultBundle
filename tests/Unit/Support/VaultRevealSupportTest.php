<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Support;

use LogicException;
use Nowo\VaultBundle\Support\VaultAttachmentFilename;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\VarDumper\Cloner\VarCloner;
use Symfony\Component\VarDumper\Dumper\CliDumper;

use function bin2hex;
use function json_encode;
use function ob_get_clean;
use function ob_start;
use function print_r;
use function random_bytes;
use function serialize;
use function str_repeat;
use function unserialize;
use function var_dump;
use function var_export;

use const JSON_THROW_ON_ERROR;

final class VaultRevealSupportTest extends TestCase
{
    public function testRevealedValueHidesItself(): void
    {
        $marker = 'MARK' . bin2hex(random_bytes(16));
        $value  = new VaultRevealedValue($marker);

        self::assertSame($marker, $value->get());
        self::assertSame(['value' => '***'], $value->__debugInfo());
        ob_start();
        var_dump($value);
        $dump = (string) ob_get_clean();
        self::assertStringNotContainsString($marker, $dump);
        self::assertStringContainsString('***', $dump);
        self::assertStringNotContainsString($marker, print_r($value, true));
        self::assertSame(['a', 'b'], (new VaultRevealedValue(['a', 'b']))->get());

        $this->expectException(LogicException::class);
        serialize($value);
    }

    /**
     * 2.9.0: VarDumper reads the properties even with `__debugInfo()`, so the value may not be in one.
     */
    public function testNoDumpShowsARevealedValue(): void
    {
        $marker = 'MARK' . bin2hex(random_bytes(16));
        foreach ([$marker, [$marker]] as $content) {
            $value = new VaultRevealedValue($content);
            ob_start();
            var_dump($value, [$value], (array) $value);
            $dump = ob_get_clean() . print_r($value, true) . var_export($value, true) . json_encode($value, JSON_THROW_ON_ERROR)
                . (new CliDumper())->dump((new VarCloner())->cloneVar(['value' => $value]), true);

            self::assertStringNotContainsString($marker, $dump);
            self::assertSame($content, $value->get(), 'still readable');
        }
        self::assertTrue((new ReflectionMethod(VaultRevealedValue::class, '__clone'))->isPrivate(), 'a clone would lose the value');
    }

    public function testRevealedValueRefusesUnserialize(): void
    {
        $this->expectException(LogicException::class);
        unserialize('O:43:"Nowo\VaultBundle\Support\VaultRevealedValue":1:{s:5:"value";s:1:"x";}');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function names(): iterable
    {
        yield 'path traversal' => ['../../x', 'x'];
        yield 'windows path' => ['C:\\Users\\a\\scan.pdf', 'scan.pdf'];
        yield 'quote' => ['a"b.pdf', 'ab.pdf'];
        yield 'control characters' => ["scan\x07\r\n.pdf", 'scan.pdf'];
        yield '300 characters' => [str_repeat('n', 300), str_repeat('n', 100)];
        yield 'empty' => ['', 'attachment.bin'];
        yield 'dot dot' => ['..', 'attachment.bin'];
        yield 'unicode' => ['résumé.pdf', 'résumé.pdf'];
    }

    #[DataProvider('names')]
    public function testFilenameSanitiser(string $name, string $expected): void
    {
        self::assertSame($expected, VaultAttachmentFilename::sanitize($name));
    }

    public function testContentDisposition(): void
    {
        self::assertSame("attachment; filename=\"r_sum_.pdf\"; filename*=UTF-8''r%C3%A9sum%C3%A9.pdf", VaultAttachmentFilename::contentDisposition('résumé.pdf'));
        self::assertSame("attachment; filename=\"attachment.bin\"; filename*=UTF-8''attachment.bin", VaultAttachmentFilename::contentDisposition('/'));
    }
}
