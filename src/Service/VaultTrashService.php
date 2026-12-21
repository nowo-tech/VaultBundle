<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use DateTimeImmutable;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultFolderChangeEvent;
use Nowo\VaultBundle\Event\VaultGrantChangeEvent;
use Nowo\VaultBundle\Event\VaultItemChangeEvent;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Repository\VaultFolderRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultGrantExpiryRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Support\UserIdResolver;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

/**
 * Moves items and folders to the trash, restores and purges them.
 *
 * Since 1.16.0 purging an item or folder deletes its grants in the same transaction (no orphan grants) and emits
 * GRANT_REVOKED (reason `resource_purged`) per grant; item changes emit ITEM_CHANGED.
 */
final readonly class VaultTrashService
{
    /**
     * Stores the item and folder repositories, the optional logger and the optional 1.16.0 collaborators.
     */
    public function __construct(
        private VaultItemRepositoryInterface $itemRepository,
        private VaultFolderRepositoryInterface $folderRepository,
        private ?LoggerInterface $logger = null,
        private ?VaultGrantExpiryRepositoryInterface $grantRepository = null,
        private ?VaultGrantService $grantService = null,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?ClockInterface $clock = null,
        private ?VaultClientOriginStack $origins = null,
    ) {
    }

    /**
     * Soft-deletes an item.
     *
     * @deprecated since 2.1.0: host code calls {@see VaultItemCommandsInterface::moveToTrash()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function moveItemToTrash(VaultItem $item, ?object $actor = null): void
    {
        $item->markDeleted();
        $this->itemRepository->save($item);
        $this->itemChanged($item, VaultItemChangeEvent::KIND_TRASHED, $actor);
    }

    /**
     * Restores a soft-deleted item.
     *
     * @deprecated since 2.1.0: host code calls {@see VaultItemCommandsInterface::restore()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function restoreItem(VaultItem $item, ?object $actor = null): void
    {
        $item->restore();
        $this->itemRepository->save($item);
        $this->itemChanged($item, VaultItemChangeEvent::KIND_RESTORED, $actor);
    }

    /**
     * Permanently deletes an item (and, since 1.16.0, its grants in the same transaction).
     *
     * @deprecated since 2.1.0: host code calls {@see VaultItemCommandsInterface::purge()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function purgeItem(VaultItem $item, ?object $actor = null): void
    {
        $id       = $item->getId();
        $ownerKey = $item->getOwner()->key();
        $grants   = $this->purge($item);
        $this->logger()->info('Vault item purged.', ['bundle' => 'nowo_vault', 'action' => 'item_purge', 'item_id' => $id]);
        $this->grantsPurged($grants, $ownerKey);
        $this->eventDispatcher?->dispatch(
            new VaultItemChangeEvent($actor !== null ? UserIdResolver::getId($actor) : null, $id, $ownerKey, VaultItemChangeEvent::KIND_PURGED, false, $this->now(), $this->origins?->current()),
            VaultEvents::ITEM_CHANGED,
        );
    }

    /**
     * Soft-deletes a folder after detaching its active items; returns how many were detached.
     *
     * @param object|null $actor the user making the change (FOLDER_CHANGED actor id, 2.9.0)
     *
     * @deprecated since 2.1.0: host code calls {@see VaultFolderCommandsInterface::moveToTrash()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function moveFolderToTrash(VaultFolder $folder, ?object $actor = null): int
    {
        $detached = $this->itemRepository->detachItemsFromFolder($folder);
        $folder->markDeleted();
        $this->folderRepository->save($folder);
        $this->folderChanged($folder->getId(), $folder->getOwner()->key(), VaultFolderChangeEvent::KIND_TRASHED, $actor);

        return $detached;
    }

    /**
     * Restores a soft-deleted folder.
     *
     * @param object|null $actor the user making the change (FOLDER_CHANGED actor id, 2.9.0)
     *
     * @deprecated since 2.1.0: host code calls {@see VaultFolderCommandsInterface::restore()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function restoreFolder(VaultFolder $folder, ?object $actor = null): void
    {
        $folder->restore();
        $this->folderRepository->save($folder);
        $this->folderChanged($folder->getId(), $folder->getOwner()->key(), VaultFolderChangeEvent::KIND_RESTORED, $actor);
    }

    /**
     * Permanently deletes a folder (and, since 1.16.0, its grants in the same transaction).
     *
     * @param object|null $actor the user making the change (FOLDER_CHANGED actor id, 2.9.0)
     *
     * @deprecated since 2.1.0: host code calls {@see VaultFolderCommandsInterface::purge()} (ids and VaultUserRef, views returned); in 3.0
     *             this entity / UserInterface signature becomes internal to the bundle
     */
    public function purgeFolder(VaultFolder $folder, ?object $actor = null): void
    {
        $id       = $folder->getId();
        $ownerKey = $folder->getOwner()->key();
        $grants   = $this->purge($folder);
        $this->logger()->info('Vault folder purged.', ['bundle' => 'nowo_vault', 'action' => 'folder_purge', 'folder_id' => $id]);
        $this->grantsPurged($grants, $ownerKey);
        $this->folderChanged($id, $ownerKey, VaultFolderChangeEvent::KIND_PURGED, $actor);
    }

    /**
     * FOLDER_CHANGED after the vault's flush (1.19.0): ids only.
     */
    private function folderChanged(string $folderId, string $ownerKey, string $kind, ?object $actor): void
    {
        $this->eventDispatcher?->dispatch(
            new VaultFolderChangeEvent($actor !== null ? UserIdResolver::getId($actor) : null, $folderId, $ownerKey, $kind, $this->now(), $this->origins?->current()),
            VaultEvents::FOLDER_CHANGED,
        );
    }

    /**
     * Deletes the resource, with its grants when the 1.16.0 grant repository is wired.
     *
     * @return list<VaultGrant>
     */
    private function purge(VaultItem|VaultFolder $resource): array
    {
        if ($this->grantRepository instanceof VaultGrantExpiryRepositoryInterface) {
            return $this->grantRepository->purgeResourceWithGrants($resource);
        }

        // @igor-ignore - Service coordinates I/O or request-scoped work; not unsafe worker singleton state.
        $resource instanceof VaultItem ? $this->itemRepository->remove($resource) : $this->folderRepository->remove($resource);

        return [];
    }

    /**
     * @param list<VaultGrant> $grants
     */
    private function grantsPurged(array $grants, string $ownerKey): void
    {
        foreach ($grants as $grant) {
            $this->grantService?->dispatchChange(VaultEvents::GRANT_REVOKED, $grant, null, VaultGrantChangeEvent::REASON_RESOURCE_PURGED, ownerKey: $ownerKey);
        }
    }

    private function itemChanged(VaultItem $item, string $kind, ?object $actor): void
    {
        $this->eventDispatcher?->dispatch(
            new VaultItemChangeEvent($actor !== null ? UserIdResolver::getId($actor) : null, $item->getId(), $item->getOwner()->key(), $kind, false, $this->now(), $this->origins?->current()),
            VaultEvents::ITEM_CHANGED,
        );
    }

    private function now(): DateTimeImmutable
    {
        return $this->clock?->now() ?? new DateTimeImmutable();
    }

    /**
     * Returns the injected logger (REQ-OBS-001), or a no-op logger when none is wired.
     */
    private function logger(): LoggerInterface
    {
        return $this->logger ?? new NullLogger();
    }
}
