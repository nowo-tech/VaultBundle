<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultInvalidFieldsException;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\View\VaultFolderView;
use SensitiveParameter;

/**
 * Folders for an API client (2.9.0): the same rules for the origin, the expected owner key, the two refusals and
 * {@see TransientStorageFailure} (nothing saved, call again) as {@see VaultClientItemsInterface}.
 *
 * Implemented by the kit only; methods may be added in minor releases.
 */
interface VaultClientFoldersInterface
{
    /**
     * Creates a folder in the person's own vault (`user:<own id>`) or in a scope.
     *
     * @throws VaultAccessDeniedException also for a parent of another owner
     * @throws VaultActionForbiddenException for a scope the person is in but may not create in
     * @throws VaultInvalidFieldsException for a bad `name`
     * @throws TransientStorageFailure
     */
    public function create(VaultClientCall $call, string $ownerKey, #[SensitiveParameter] string $name, ?string $parentId = null): VaultFolderView;

    /**
     * Renames an active folder: the personal owner, or a scope member who may Share it.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     * @throws VaultInvalidFieldsException for a bad `name`
     * @throws TransientStorageFailure
     */
    public function rename(VaultClientCall $call, string $ownerKey, string $folderId, #[SensitiveParameter] string $name): VaultFolderView;

    /**
     * Moves the folder to the trash and takes its active items out of it. Repeatable: 0 and no event for a folder that is
     * already there, for a person who may restore it.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     * @throws TransientStorageFailure
     *
     * @return int how many items left the folder
     */
    public function moveToTrash(VaultClientCall $call, string $ownerKey, string $folderId): int;

    /**
     * Restores the folder (its former items stay outside). Repeatable: an active folder is returned without an event. A
     * person who may not restore it gets the answer for an unknown folder.
     *
     * @throws VaultAccessDeniedException
     * @throws TransientStorageFailure
     */
    public function restore(VaultClientCall $call, string $ownerKey, string $folderId): VaultFolderView;
}
