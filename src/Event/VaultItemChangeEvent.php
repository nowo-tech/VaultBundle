<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Event;

use DateTimeImmutable;
use Nowo\VaultBundle\ValueObject\VaultClientOrigin;
use Symfony\Contracts\EventDispatcher\Event;

/**
 * ITEM_CHANGED (1.16.0, Q-B8): an item was created, updated, trashed, restored, purged or moved. Ids only (no title,
 * no payload); dispatched after the flush. Feeds a host activity log.
 */
final class VaultItemChangeEvent extends Event
{
    public const KIND_CREATED  = 'created';
    public const KIND_UPDATED  = 'updated';
    public const KIND_TRASHED  = 'trashed';
    public const KIND_RESTORED = 'restored';
    public const KIND_PURGED   = 'purged';
    public const KIND_MOVED    = 'moved';

    /** Names in {@see getChangedFields()} besides the payload fields (2.9.0). */
    public const FIELD_TITLE      = 'title';
    public const FIELD_FOLDER     = 'folder';
    public const FIELD_TAGS       = 'tags';
    public const FIELD_ATTACHMENT = 'attachment';

    /**
     * Creates the event.
     *
     * @param list<string>|null $changedFields names only, never a value (see {@see getChangedFields()})
     */
    public function __construct(
        private readonly ?string $actorId,
        private readonly string $itemId,
        private readonly string $ownerKey,
        private readonly string $kind,
        private readonly bool $secretChanged,
        private readonly DateTimeImmutable $occurredAt,
        private readonly ?VaultClientOrigin $clientOrigin = null,
        private readonly ?array $changedFields = null,
    ) {
    }

    /**
     * Where the API client call that caused this event comes from (2.9.0). Null: the web, the browser extension, a
     * command or host code.
     */
    public function getClientOrigin(): ?VaultClientOrigin
    {
        return $this->clientOrigin;
    }

    /**
     * Names of what changed (2.9.0): payload field names, `title`, `folder`, `tags` and `attachment`. Never a value.
     *
     * Null: not known (the stored payload could not be decrypted, or it holds a field the vault does not know), and
     * for the kinds `created`, `trashed`, `restored` and `purged`. An empty list: saved without a change of these.
     *
     * @return list<string>|null
     */
    public function getChangedFields(): ?array
    {
        return $this->changedFields;
    }

    /**
     * Actor user id, or null when unknown (system).
     */
    public function getActorId(): ?string
    {
        return $this->actorId;
    }

    /**
     * Item id.
     */
    public function getItemId(): string
    {
        return $this->itemId;
    }

    /**
     * Owner key (`user:<id>` / `scope:<key>`).
     */
    public function getOwnerKey(): string
    {
        return $this->ownerKey;
    }

    /**
     * One of the KIND_* constants.
     */
    public function getKind(): string
    {
        return $this->kind;
    }

    /**
     * Whether a secret field changed (created items: true).
     */
    public function isSecretChanged(): bool
    {
        return $this->secretChanged;
    }

    /**
     * When the change happened.
     */
    public function getOccurredAt(): DateTimeImmutable
    {
        return $this->occurredAt;
    }
}
