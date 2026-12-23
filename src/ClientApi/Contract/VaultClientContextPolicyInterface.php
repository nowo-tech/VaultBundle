<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientContext;
use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;

/**
 * Which vaults belong to the context a client works in (2.10.0): the personal space, an organization, a project. The
 * application implements it; the API needs it (`nowo_vault.client_api.context_policy`).
 *
 * It narrows what a request can reach and never widens it: the vault checks membership and grants itself afterwards.
 * Decide for the person in the call, never for the signed-in web session.
 */
interface VaultClientContextPolicyInterface
{
    /**
     * The contexts this person can choose, for `GET /me`.
     *
     * @return list<VaultClientContext>
     */
    public function contextsFor(VaultClientPrincipal $principal): array;

    /**
     * The vaults and the features of one context, or null when the person may not use it: not a member, or the vault is
     * closed for this person **in this context**. This is the answer the API relies on; a source of tokens that checks the
     * module may have checked it for another context.
     */
    public function vaultsIn(VaultClientPrincipal $principal, string $contextKey): ?VaultClientVaults;

    /**
     * Whether this person may open personal items of that owner now, although the owner shared them. Answer no when the two
     * people no longer share an organization. It is asked in the list and on every item route.
     *
     * It does not say in which context: implement {@see VaultClientSharedContextPolicyInterface} (2.11.0) to get the context
     * of the request, and the vault no longer asks this method.
     */
    public function mayOpenSharedFrom(VaultClientPrincipal $principal, string $ownerUserId): bool;
}
