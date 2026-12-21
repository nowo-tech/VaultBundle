<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\Internal;

use LogicException;
use Nowo\VaultBundle\Internal\HiddenInput;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

use function ob_get_clean;
use function ob_start;
use function print_r;
use function serialize;
use function strtoupper;
use function var_dump;
use function var_export;

/**
 * 2.9.0 (audit ZOF-L2): what a write unit's closure captures shows nothing in a dump.
 */
final class HiddenInputTest extends TestCase
{
    #[Test]
    public function itGivesItsValuesBackButNoDumpShowsThem(): void
    {
        $value = strtoupper('hidden-input-mark');
        $input = new HiddenInput(['title' => $value, 'tags' => [$value]]);

        self::assertSame(['title' => $value, 'tags' => [$value]], $input->values());
        ob_start();
        var_dump($input);
        $dumped = (string) ob_get_clean();
        foreach ([$dumped, print_r($input, true), var_export($input, true)] as $text) {
            self::assertStringNotContainsString($value, $text);
        }
        self::assertSame(['values' => '***'], $input->__debugInfo());
    }

    #[Test]
    public function itCannotBeSerialized(): void
    {
        $this->expectException(LogicException::class);
        serialize(new HiddenInput(['title' => 'x']));
    }
}
