<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * CLIENT_LOGGED_OUT (2.10.0): a client signed out. Sent after the application's token revoker answered; `revoked` is false
 * when there is none, and the token then lives until it expires. A listener that throws is logged and changes nothing.
 */
final class VaultClientLoggedOutEvent extends Event
{
    public function __construct(
        private readonly string $userId,
        private readonly string $tokenId,
        private readonly string $channel,
        private readonly string $requestId,
        private readonly bool $revoked,
        private readonly ?VaultClientOrigin $clientOrigin = null,
    ) {
    }

    /**
     * Who signed out.
     */
    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * The session that ended (its id, never the token).
     */
    public function getTokenId(): string
    {
        return $this->tokenId;
    }

    /**
     * The kind of client.
     */
    public function getChannel(): string
    {
        return $this->channel;
    }

    /**
     * The request id the client got too.
     */
    public function getRequestId(): string
    {
        return $this->requestId;
    }

    /**
     * Whether the application ended the session on the server.
     */
    public function isRevoked(): bool
    {
        return $this->revoked;
    }

    /**
     * Where the call comes from. Null: a sign-out has no context.
     */
    public function getClientOrigin(): ?VaultClientOrigin
    {
        return $this->clientOrigin;
    }
}
