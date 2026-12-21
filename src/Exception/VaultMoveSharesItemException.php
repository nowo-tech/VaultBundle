<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use DomainException;
use Nowo\VaultBundle\Service\VaultClientItemsInterface;

/**
 * The move would share the item (2.9.0): the target folder has active grants, and the caller of
 * {@see VaultClientItemsInterface::patch()} did not allow that explicitly. Nothing was saved.
 */
final class VaultMoveSharesItemException extends DomainException
{
    public function __construct()
    {
        parent::__construct('The move would share the vault item with the people of the folder.');
    }
}
