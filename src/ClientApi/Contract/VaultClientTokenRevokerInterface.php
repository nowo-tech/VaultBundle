<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use SensitiveParameter;

/**
 * Ends the session of the client on `POST /logout` (2.10.0). Optional (`nowo_vault.client_api.token_revoker`): without
 * it the sign-out answers 204, `/me` says `serverLogout: false`, and the token lives until it expires.
 *
 * It is also asked when the vault is closed for the person: a session must always be able to end.
 */
interface VaultClientTokenRevokerInterface
{
    /**
     * Revokes the session of this token and deletes its check secret. Repeating it is not an error. Find the session by
     * the token: the principal is only there to help.
     *
     * @param VaultClientPrincipal|null $principal null when your resolver threw a {@see VaultModuleForbiddenException}
     *                                             without the person
     * @param string $bearerToken the token as it was sent; never log it
     */
    public function revoke(?VaultClientPrincipal $principal, #[SensitiveParameter] string $bearerToken, VaultClientRequest $request): void;
}
