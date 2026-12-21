<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use SensitiveParameter;

/**
 * Ends the session of the client on `POST /logout` (2.10.0). Optional (`nowo_vault.client_api.token_revoker`): without
 * it the sign-out answers 204, `/me` says `serverLogout: false`, and the token lives until it expires.
 */
interface VaultClientTokenRevokerInterface
{
    /**
     * Revokes this session and deletes its check secret. Repeating it is not an error.
     *
     * @param string $bearerToken the token as it was sent; never log it
     */
    public function revoke(VaultClientPrincipal $principal, #[SensitiveParameter] string $bearerToken, VaultClientRequest $request): void;
}
