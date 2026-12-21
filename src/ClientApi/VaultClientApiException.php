<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use RuntimeException;

use function max;

/**
 * A refusal of the client API (2.10.0): status, stable error code, headers and the extra members of the error body. It
 * never carries a submitted value. {@see VaultClientApiListener} renders it.
 *
 * @internal
 */
final class VaultClientApiException extends RuntimeException
{
    /**
     * @param array<string, string> $headers
     * @param array<string, list<string>|scalar> $extra
     */
    public function __construct(
        public readonly int $status,
        public readonly string $error,
        public readonly array $headers = [],
        public readonly array $extra = [],
    ) {
        parent::__construct($error);
    }

    /**
     * `422` with the names of what was refused, never a value.
     *
     * @param list<string> $names
     */
    public static function invalid(string $error, array $names = []): self
    {
        return new self(422, $error, [], $names === [] ? [] : ['fields' => $names]);
    }

    /**
     * @param array<string, list<string>|scalar> $extra
     */
    public static function rateLimited(int $retryAfter, string $error = 'rate_limited', array $extra = []): self
    {
        return new self(429, $error, ['Retry-After' => (string) max(1, $retryAfter)], $extra);
    }

    /**
     * `503`: something the answer needs did not work, and nothing was given out.
     */
    public static function unavailable(): self
    {
        return new self(503, 'unavailable');
    }
}
