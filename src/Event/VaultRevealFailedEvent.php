<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

use DateTimeImmutable;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * REVEAL_FAILED (2.11.0): a reveal, copy, details or attachment download passed the access check, the veto and the limits,
 * and then failed, so nothing was given out (the routes answer 503). It names the same things as the audit event of a
 * reveal that works, and where the call came from: the channel (`web`, `extension` or the channel of an API client) and,
 * for a client call, its origin.
 *
 * Ids and names only: no property can hold a value, a key or the message of an exception. A listener that throws is
 * logged and changes nothing.
 */
final class VaultRevealFailedEvent extends Event
{
    /** The stored value could not be decrypted. */
    public const REASON_DECRYPTION_FAILED = 'decryption_failed';

    /** A listener of the audit event threw. */
    public const REASON_AUDIT_FAILED = 'audit_failed';

    /** The client item limit could not be counted. */
    public const REASON_LIMIT_UNAVAILABLE = 'limit_unavailable';

    /**
     * @param list<string> $fields the field names that were asked for, never their values
     * @param string $reason one of the REASON_* constants
     */
    public function __construct(
        private readonly ?string $userId,
        private readonly string $itemId,
        private readonly VaultItemType $itemType,
        private readonly array $fields,
        private readonly string $channel,
        private readonly string $purpose,
        private readonly string $ownerKey,
        private readonly DateTimeImmutable $occurredAt,
        private readonly string $reason,
        private readonly ?VaultClientOrigin $clientOrigin = null,
    ) {
    }

    /**
     * The id of the person (null when the user object has no id).
     */
    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function getItemId(): string
    {
        return $this->itemId;
    }

    public function getItemType(): VaultItemType
    {
        return $this->itemType;
    }

    /**
     * @return list<string>
     */
    public function getFields(): array
    {
        return $this->fields;
    }

    /**
     * `web`, `extension`, or the channel of the API client (e.g. `desktop`).
     */
    public function getChannel(): string
    {
        return $this->channel;
    }

    /**
     * `reveal`, `copy` or `attachment`.
     */
    public function getPurpose(): string
    {
        return $this->purpose;
    }

    /**
     * `user:<id>` or `scope:<key>`.
     */
    public function getOwnerKey(): string
    {
        return $this->ownerKey;
    }

    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }

    /**
     * One of the REASON_* constants.
     */
    public function getReason(): string
    {
        return $this->reason;
    }

    /**
     * The token family of the client session, as the principal resolver gave it; null on the web, the browser extension,
     * a command, host code, or when the resolver gave none.
     */
    public function getFamily(): ?string
    {
        return $this->clientOrigin?->family;
    }

    /**
     * Where the API client call comes from: session id, context and request id. Null: the web, the browser extension, a
     * command or host code.
     */
    public function getClientOrigin(): ?VaultClientOrigin
    {
        return $this->clientOrigin;
    }
}
