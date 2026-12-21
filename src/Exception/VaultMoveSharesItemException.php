<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Exception;

use DomainException;
use Nowo\VaultBundle\Service\VaultClientItemsInterface;

/**
 * The call would share the item (2.9.0): it puts the item in a folder with active grants, and the caller of
 * {@see VaultClientItemsInterface::create()}, {@see VaultClientItemsInterface::patch()} or
 * {@see VaultClientItemsInterface::restore()} did not allow that explicitly. Nothing was saved.
 */
final class VaultMoveSharesItemException extends DomainException
{
    public function __construct()
    {
        parent::__construct('The vault item would be shared with the people of the folder.');
    }
}
