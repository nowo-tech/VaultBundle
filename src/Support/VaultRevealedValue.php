<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Support;

use LogicException;
use Nowo\VaultBundle\Internal\HiddenValues;
use SensitiveParameter;

/**
 * Holder of a decrypted value on its way to the response (1.16.0). The value is kept outside the properties
 * ({@see HiddenValues}, 2.9.0), so no dump of the object (`var_dump`, `print_r`, `var_export`, VarDumper and the
 * profiler) shows it. It refuses serialization and cloning, so it cannot end up in a cache, a session or a log context
 * by accident.
 */
final readonly class VaultRevealedValue
{
    private const BAG = 'revealed';

    /**
     * @param list<string>|string $value
     */
    public function __construct(#[SensitiveParameter] string|array $value)
    {
        HiddenValues::put($this, [self::BAG => ['value' => $value]]);
    }

    /**
     * The value (a string, or a list for `websites`).
     *
     * @return list<string>|string
     */
    public function get(): string|array
    {
        /** @var list<string>|string $value */
        $value = HiddenValues::get($this, self::BAG, 'value');

        return $value;
    }

    /**
     * @return array{value: string}
     */
    public function __debugInfo(): array
    {
        return ['value' => '***'];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('A revealed vault value cannot be serialized.');
    }

    /**
     * @param array<mixed> $data
     */
    public function __unserialize(array $data): void
    {
        throw new LogicException('A revealed vault value cannot be unserialized.');
    }

    /**
     * A clone would silently lose its value.
     *
     * @codeCoverageIgnore
     */
    private function __clone()
    {
    }
}
