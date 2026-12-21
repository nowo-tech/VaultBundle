<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use LogicException;
use Nowo\VaultBundle\Internal\HiddenValues;
use SensitiveParameter;

use function base64_encode;
use function hash;
use function hash_equals;
use function preg_match;
use function random_bytes;
use function rtrim;
use function strtr;

/**
 * A check secret (2.10.0): 32 random bytes, sent as 43 base64url characters. Give {@see value()} to the client once and
 * store only {@see hash()}. A dump shows `***`.
 */
final readonly class VaultClientCheckSecret
{
    private const BAG = 'check';

    private function __construct(#[SensitiveParameter] string $value)
    {
        HiddenValues::put($this, [self::BAG => ['value' => $value]]);
    }

    /**
     * A new secret, after a full proof by the person.
     */
    public static function generate(): self
    {
        return new self(rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '='));
    }

    /**
     * What to store: SHA-256 in hexadecimal. A plain hash is enough for 256 random bits.
     */
    public static function hashOf(#[SensitiveParameter] string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * Whether the secret the client sent is the stored one, in constant time.
     */
    public static function matches(#[SensitiveParameter] string $storedHash, #[SensitiveParameter] string $sentSecret): bool
    {
        return self::isWellFormed($sentSecret) && hash_equals($storedHash, self::hashOf($sentSecret));
    }

    public static function isWellFormed(#[SensitiveParameter] string $secret): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/D', $secret) === 1;
    }

    /**
     * The secret itself, for the one answer that hands it to the client.
     */
    public function value(): string
    {
        /** @var string $value */
        $value = HiddenValues::get($this, self::BAG, 'value');

        return $value;
    }

    public function hash(): string
    {
        return self::hashOf($this->value());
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
        throw new LogicException('A vault check secret cannot be serialized.');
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
