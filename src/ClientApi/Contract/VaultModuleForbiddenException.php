<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use RuntimeException;

/**
 * The token is valid, but the application closed the vault for this person (2.10.0): `403 module_forbidden`. Pass the
 * principal when it is known: the denied event then names the person. Signing out works with and without it.
 */
final class VaultModuleForbiddenException extends RuntimeException
{
    public function __construct(public readonly ?VaultClientPrincipal $principal = null)
    {
        parent::__construct('The vault is closed for this person.');
    }
}
