<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRequest;
use SensitiveParameter;

/**
 * Turns the bearer token of an API client into the person it acts for (2.10.0). The application implements it; without
 * it (`nowo_vault.client_api.principal_resolver`) the API has no route.
 *
 * It is asked on **every** request and the answer is never cached, so a revoked token stops at the next request. Read the
 * token on the primary database, refuse the token of a disabled person, and accept only tokens made for the vault.
 */
interface VaultClientPrincipalResolverInterface
{
    /**
     * @param string $bearerToken the token as it was sent, at most 4096 bytes; never log it
     *
     * @throws VaultModuleForbiddenException when the token is valid but the vault is closed for this person
     *
     * @return VaultClientPrincipal|null null for a token that is unknown, expired, revoked or not made for the vault
     */
    public function resolve(#[SensitiveParameter] string $bearerToken, VaultClientRequest $request): ?VaultClientPrincipal;
}
