<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use RuntimeException;

/**
 * The person can see the item or folder but may not do this (2.9.0, client calls only). Never thrown for something the
 * person cannot see: that is {@see VaultAccessDeniedException}, the same answer as for an unknown id.
 */
final class VaultActionForbiddenException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Vault action forbidden.');
    }
}
