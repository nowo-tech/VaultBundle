<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Model;

/**
 * One context a person can choose (2.10.0): the key goes into the context header, the label is shown to the person.
 */
final readonly class VaultClientContext
{
    public function __construct(
        public string $key,
        public string $label,
    ) {
    }
}
