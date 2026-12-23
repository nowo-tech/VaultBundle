<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * CLIENT_DENIED (2.10.0): the client API refused a known person: a closed module, scope, context, feature, recent check, or
 * an item that does not exist or may not be opened. Since 2.11.0 also every `503 unavailable` of a known person (error
 * `unavailable`, reason one of the constants below), with the origin of the call once its context is known. Ids and codes
 * only, never a value, a token or the check secret.
 *
 * Not sent for a request without a valid token (nobody is known) and not for a spent budget. A listener that throws is
 * logged and changes nothing.
 */
final class VaultClientDeniedEvent extends Event
{
    /** Reasons of a refused recent check; the client gets the same answer for all of them. */
    public const CHECK_MISSING   = 'check_missing';
    public const CHECK_MALFORMED = 'check_malformed';
    public const CHECK_UNKNOWN   = 'check_unknown';
    public const CHECK_FOREIGN   = 'check_foreign';
    public const CHECK_EXPIRED   = 'check_expired';
    public const CHECK_FUTURE    = 'check_future';

    /**
     * Reasons of a `503 unavailable` (2.11.0): the proof storage of the application failed, the value could not be
     * decrypted, the item limit could not be counted, or the audit of the reveal failed. Nothing was given out.
     */
    public const CHECK_UNAVAILABLE = 'check_unavailable';
    public const DECRYPTION_FAILED = 'decryption_failed';
    public const LIMIT_UNAVAILABLE = 'limit_unavailable';
    public const AUDIT_FAILED      = 'audit_failed';

    public function __construct(
        private readonly string $userId,
        private readonly string $tokenId,
        private readonly string $channel,
        private readonly string $route,
        private readonly string $requestId,
        private readonly string $error,
        private readonly string $reason,
        private readonly ?string $targetId,
        private readonly ?VaultClientOrigin $clientOrigin = null,
        private readonly ?string $family = null,
    ) {
    }

    /**
     * 2.11.0: the token family of the session, as the principal resolver gave it; null when it gave none. Known also when
     * the request was refused before its context was known.
     */
    public function getFamily(): ?string
    {
        return $this->family;
    }

    /**
     * Who asked.
     */
    public function getUserId(): string
    {
        return $this->userId;
    }

    /**
     * The session (its id, never the token).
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
     * Short name of the API route, e.g. `reveal`.
     */
    public function getRoute(): string
    {
        return $this->route;
    }

    /**
     * The request id the client got too.
     */
    public function getRequestId(): string
    {
        return $this->requestId;
    }

    /**
     * The error code of the answer, e.g. `not_found`.
     */
    public function getError(): string
    {
        return $this->error;
    }

    /**
     * Why, more exactly than the client is told; the error code when there is no more to say.
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * The item, folder or tag id that was asked for, when it had the form of an id.
     */
    public function getTargetId(): ?string
    {
        return $this->targetId;
    }

    /**
     * Where the call comes from. Null when the request was refused before its context was known.
     */
    public function getClientOrigin(): ?VaultClientOrigin
    {
        return $this->clientOrigin;
    }
}
