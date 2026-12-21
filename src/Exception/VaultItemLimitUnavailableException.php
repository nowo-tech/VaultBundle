<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use RuntimeException;

/**
 * The item limit could not be counted (2.10.0): the storage failed, or a transaction was already open. Nothing was opened.
 */
final class VaultItemLimitUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The vault item limit could not be checked.');
    }
}
