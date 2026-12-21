<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ValueObject;

/**
 * One call made for an API client (2.9.0): who acts and where the call comes from. The origin is never null, so the
 * vault's client services cannot run without one.
 */
final readonly class VaultClientCall
{
    public function __construct(
        public VaultUserRef $actor,
        public VaultClientOrigin $origin,
    ) {
    }
}
