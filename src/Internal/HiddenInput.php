<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use LogicException;
use SensitiveParameter;

/**
 * Titles, fields, tags and names on their way into a write unit (2.9.0). The write services hand their work over as a
 * closure, and a closure in a stack trace shows every variable it captured. So the closure captures this object, which
 * keeps the values outside its properties ({@see HiddenValues}): no dump, cast or export shows them.
 *
 * @internal
 *
 * @template T of array<string, mixed>
 */
final readonly class HiddenInput
{
    private const BAG = 'input';

    /**
     * @param T $values
     */
    public function __construct(#[SensitiveParameter] array $values)
    {
        HiddenValues::put($this, [self::BAG => ['values' => $values]]);
    }

    /**
     * @return T
     */
    public function values(): array
    {
        /** @var T $values */
        $values = HiddenValues::get($this, self::BAG, 'values');

        return $values;
    }

    /**
     * @return array{values: string}
     */
    public function __debugInfo(): array
    {
        return ['values' => '***'];
    }

    /**
     * @return never
     */
    public function __serialize(): array
    {
        throw new LogicException('Hidden vault input cannot be serialized.');
    }

    /**
     * A clone would silently lose its values.
     *
     * @codeCoverageIgnore
     */
    private function __clone()
    {
    }
}
