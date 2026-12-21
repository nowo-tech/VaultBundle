<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use DateTimeImmutable;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Support\UserIdResolver;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_keys;
use function array_replace;
use function array_values;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;

/**
 * Updates vault items and re-encrypts their payload.
 *
 * Since 1.16.0 it records `secret_changed_at` only when a secret field changed (compared in memory with the stored
 * payload) and emits ITEM_CHANGED (`updated`, plus `moved` when the folder changed). Since 2.9.0 the event also has the
 * names of the changed fields.
 */
final readonly class VaultItemUpdater
{
    /**
     * Creates the service with the item repository, the payload cryptographer and the optional 1.16.0 collaborators.
     */
    public function __construct(
        private VaultItemRepositoryInterface $itemRepository,
        private VaultPayloadCryptographerInterface $cryptographer,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?ClockInterface $clock = null,
        private ?VaultClientOriginStack $origins = null,
    ) {
    }

    /**
     * Updates title, encrypted payload and folder of an item and persists it.
     *
     * @param array<string, mixed> $payload
     * @param object|null $actor the user making the change (ITEM_CHANGED actor id)
     * @param list<string> $alsoChanged names of what the caller changes itself in the same unit (`tags`), for the event's
     *                                  changed fields (2.9.0)
     *
     * @deprecated since 2.1.0: host code calls {@see VaultItemCommandsInterface::update()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function update(
        #[SensitiveParameter]
        VaultItem $item,
        #[SensitiveParameter]
        string $title,
        #[SensitiveParameter]
        array $payload,
        ?VaultFolder $folder = null,
        ?object $actor = null,
        array $alsoChanged = [],
    ): VaultItem {
        $type          = $item->getItemType();
        $stored        = $this->storedPayload($item);
        $secretChanged = $stored === null || $this->secretChanged($type, $stored, $payload);
        $moved         = $item->getFolder()?->getId() !== $folder?->getId();
        $fields        = $stored === null ? null : $this->changedPayloadFields($type, $stored, $payload);
        $changed       = $fields === null ? null : $this->changedNames($item->getTitle() !== $title, $fields, $moved, $alsoChanged);
        $now           = $this->clock?->now() ?? new DateTimeImmutable();

        $item->setTitle($title);
        $item->setCiphertext($this->cryptographer->encrypt($payload));
        $item->setFolder($folder);
        if ($secretChanged) {
            $item->markSecretChanged($now);
        }
        $this->itemRepository->save($item);

        $actorId = $actor !== null ? UserIdResolver::getId($actor) : null;
        $this->dispatch($actorId, $item, VaultItemChangeEvent::KIND_UPDATED, $secretChanged, $now, $changed);
        if ($moved) {
            $this->dispatch($actorId, $item, VaultItemChangeEvent::KIND_MOVED, false, $now, [VaultItemChangeEvent::FIELD_FOLDER]);
        }

        return $item;
    }

    /**
     * Moves an item to another folder of its owner (null: no folder) without touching its content (2.1.0, for
     * {@see VaultItemCommandsInterface::move()}): emits ITEM_CHANGED `moved` when the folder changed. The caller checks
     * that the folder belongs to the item's owner.
     *
     * @param object|null $actor the user making the change (ITEM_CHANGED actor id)
     *
     * @internal host code calls {@see VaultItemCommandsInterface::move()}
     */
    public function move(#[SensitiveParameter] VaultItem $item, ?VaultFolder $folder, ?object $actor = null): VaultItem
    {
        if ($item->getFolder()?->getId() === $folder?->getId()) {
            return $item;
        }

        $item->setFolder($folder);
        $this->itemRepository->save($item);
        $this->dispatch($actor !== null ? UserIdResolver::getId($actor) : null, $item, VaultItemChangeEvent::KIND_MOVED, false, $this->clock?->now() ?? new DateTimeImmutable(), [VaultItemChangeEvent::FIELD_FOLDER]);

        return $item;
    }

    /**
     * Applies a partial change in one save (2.9.0, for {@see VaultClientItemsInterface::patch()}): the given payload
     * fields replace the stored ones and every other stored field stays, the attachment included. The payload is encrypted
     * again only when a field really changed. Emits ITEM_CHANGED `updated` with every changed name, plus `moved` when the
     * folder changed; nothing changed: no save and no event. The caller holds the row lock, checked the rights and the
     * folder's owner, and writes the tags in the same unit.
     *
     * @internal
     *
     * @param array<string, list<string>|string> $changes payload field name => new value ('' or [] clears it)
     *
     * @throws VaultDecryptionFailedException when fields change and the stored payload cannot be decrypted
     */
    public function patch(
        #[SensitiveParameter]
        VaultItem $item,
        #[SensitiveParameter]
        string $title,
        #[SensitiveParameter]
        array $changes,
        ?VaultFolder $folder,
        bool $tagsChanged,
        object $actor,
    ): VaultItem {
        $type          = $item->getItemType();
        $fields        = [];
        $payload       = [];
        $secretChanged = false;
        if ($changes !== []) {
            $stored        = $this->storedPayload($item) ?? throw new VaultDecryptionFailedException();
            $payload       = array_replace($stored, $changes);
            $fields        = $this->changedPayloadFields($type, $stored, $payload) ?? [];
            $secretChanged = $this->secretChanged($type, $stored, $payload);
        }

        $moved   = $item->getFolder()?->getId() !== $folder?->getId();
        $changed = $this->changedNames($item->getTitle() !== $title, $fields, $moved, $tagsChanged ? [VaultItemChangeEvent::FIELD_TAGS] : []);
        if ($changed === []) {
            return $item;
        }

        $now = $this->clock?->now() ?? new DateTimeImmutable();
        $item->setTitle($title);
        $item->setFolder($folder);
        if ($fields !== []) {
            $item->setCiphertext($this->cryptographer->encrypt($payload));
        }
        if ($secretChanged) {
            $item->markSecretChanged($now);
        }
        $this->itemRepository->save($item);

        $actorId = UserIdResolver::getId($actor);
        $this->dispatch($actorId, $item, VaultItemChangeEvent::KIND_UPDATED, $secretChanged, $now, $changed);
        if ($moved) {
            $this->dispatch($actorId, $item, VaultItemChangeEvent::KIND_MOVED, false, $now, [VaultItemChangeEvent::FIELD_FOLDER]);
        }

        return $item;
    }

    /**
     * Payload keys whose change counts as a secret change for the type (the secret fields, plus the attachment).
     *
     * @return list<string>
     */
    public static function secretKeys(VaultItemType $type): array
    {
        $keys = VaultItemFormData::secretPayloadFields($type);
        if (in_array($type, VaultItemType::documentTypes(), true)) {
            $keys[] = 'attachmentContent';
        }

        return $keys;
    }

    /**
     * Whether a secret field differs between the stored payload and the new one (both already in this process).
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $payload
     */
    private function secretChanged(VaultItemType $type, #[SensitiveParameter] array $stored, #[SensitiveParameter] array $payload): bool
    {
        foreach (self::secretKeys($type) as $key) {
            if ($this->text($stored[$key] ?? null) !== $this->text($payload[$key] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored payload, or null when it cannot be decrypted (the reason never leaves this method).
     *
     * @return array<string, mixed>|null
     */
    private function storedPayload(VaultItem $item): ?array
    {
        try {
            return $this->cryptographer->decrypt($item->getCiphertext());
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Names of the payload fields that differ (2.9.0), `attachment` for the file. Only names of the vault's own list
     * leave: host code may have stored other keys, and such a key is part of the encrypted content. When one of those
     * differs the answer is null (not known), never its name and never "nothing changed".
     *
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $payload
     *
     * @return list<string>|null
     */
    private function changedPayloadFields(VaultItemType $type, #[SensitiveParameter] array $stored, #[SensitiveParameter] array $payload): ?array
    {
        $names = [];
        foreach (VaultItemFormData::payloadFields($type) as $name) {
            if ($this->comparable($stored[$name] ?? null) !== $this->comparable($payload[$name] ?? null)) {
                $names[] = $name;
            }
            unset($stored[$name], $payload[$name]);
        }

        $attachment = false;
        foreach (['attachmentName', 'attachmentContent'] as $key) {
            $attachment = $attachment || $this->comparable($stored[$key] ?? null) !== $this->comparable($payload[$key] ?? null);
            unset($stored[$key], $payload[$key]);
        }
        if ($attachment) {
            $names[] = VaultItemChangeEvent::FIELD_ATTACHMENT;
        }

        foreach (array_keys($stored + $payload) as $other) {
            if ($this->comparable($stored[$other] ?? null) !== $this->comparable($payload[$other] ?? null)) {
                return null;
            }
        }

        return $names;
    }

    /**
     * @param list<string> $fields
     * @param list<string> $others
     *
     * @return list<string>
     */
    private function changedNames(bool $title, array $fields, bool $moved, array $others): array
    {
        return [...($title ? [VaultItemChangeEvent::FIELD_TITLE] : []), ...$fields, ...($moved ? [VaultItemChangeEvent::FIELD_FOLDER] : []), ...$others];
    }

    /**
     * A field value for a comparison: a missing field is an empty one, a list (`websites`) is compared without its empty
     * rows and its keys.
     */
    private function comparable(#[SensitiveParameter] mixed $value): mixed
    {
        if (is_array($value)) {
            $value = array_values(array_filter($value, static fn (mixed $entry): bool => $entry !== '' && $entry !== null));

            return $value === [] ? '' : $value;
        }

        return $value === null || is_scalar($value) ? (string) $value : $value;
    }

    private function text(#[SensitiveParameter] mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /**
     * @param list<string>|null $changedFields
     */
    private function dispatch(?string $actorId, #[SensitiveParameter] VaultItem $item, string $kind, bool $secretChanged, DateTimeImmutable $now, ?array $changedFields): void
    {
        $this->eventDispatcher?->dispatch(
            new VaultItemChangeEvent($actorId, $item->getId(), $item->getOwner()->key(), $kind, $secretChanged, $now, $this->origins?->current(), $changedFields),
            VaultEvents::ITEM_CHANGED,
        );
    }
}
