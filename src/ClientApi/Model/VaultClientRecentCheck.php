<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Model;

use DateTimeImmutable;

/**
 * The stored proof behind a check secret (2.10.0): whose it is, for which session, and when the person proved it.
 */
final readonly class VaultClientRecentCheck
{
    /**
     * @param string $userId the person who proved it, as stored
     * @param string $tokenId the session it was made for, as stored
     * @param DateTimeImmutable $provedAt when the person proved it, not when the secret was fetched or used
     * @param string $method how, for the application's audit, e.g. `password+totp`
     */
    public function __construct(
        public string $userId,
        public string $tokenId,
        public DateTimeImmutable $provedAt,
        public string $method = '',
    ) {
    }
}
