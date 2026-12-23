<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;

/**
 * A context policy that answers about colleagues **in the context of the request** (2.11.0). Implement it instead of the
 * plain {@see VaultClientContextPolicyInterface} on the same service (`nowo_vault.client_api.context_policy`): the vault
 * then asks {@see self::mayOpenSharedFromInContext()} and never {@see VaultClientContextPolicyInterface::mayOpenSharedFrom()}.
 *
 * The context key is the one the request named and {@see VaultClientContextPolicyInterface::vaultsIn()} accepted, so the
 * answer needs no state of the request in the service (FrankenPHP worker mode, kernel reset off).
 */
interface VaultClientSharedContextPolicyInterface extends VaultClientContextPolicyInterface
{
    /**
     * Whether this person may open personal items of that owner now, in this context, although the owner shared them.
     * Answer no unless both people are active members of the organization of this context. It is asked in the list and
     * on every item route, once per request and owner.
     *
     * @param string $contextKey the context key of the request, never empty
     */
    public function mayOpenSharedFromInContext(VaultClientPrincipal $principal, string $ownerUserId, string $contextKey): bool;
}
