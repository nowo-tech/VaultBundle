<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Contract;

use Nowo\VaultBundle\ClientApi\Model\VaultClientPrincipal;
use Nowo\VaultBundle\ClientApi\Model\VaultClientRecentCheck;
use Nowo\VaultBundle\ClientApi\VaultClientCheckSecret;
use SensitiveParameter;

/**
 * The proof that the person was at the keyboard a moment ago (2.10.0). The application implements it; `reveal` cannot be
 * turned on without it (`nowo_vault.client_api.recent_check`).
 *
 * The application makes a check secret after a full proof (password and second factor, or a passkey), gives it to the
 * client once and stores only its hash, one row per session ({@see VaultClientCheckSecret} makes, hashes and compares).
 */
interface VaultClientRecentCheckInterface
{
    /**
     * Finds the row by the session (`tokenId`) **and** the person (`userId`) of the principal, never by the secret, and
     * compares the hash with {@see VaultClientCheckSecret::matches()}.
     *
     * The vault then compares the session, the person and the time itself.
     *
     * @param string $checkSecret 43 base64url characters; never log it
     *
     * @return VaultClientRecentCheck|null null when there is no such row or the secret is another one
     */
    public function verify(VaultClientPrincipal $principal, #[SensitiveParameter] string $checkSecret): ?VaultClientRecentCheck;
}
