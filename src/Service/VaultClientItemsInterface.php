<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use InvalidArgumentException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultInvalidFieldsException;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Exception\VaultItemCreateDeniedException;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\View\VaultItemDetailView;
use Nowo\VaultBundle\View\VaultItemView;
use SensitiveParameter;

/**
 * Items for an API client (2.9.0). Every call has an origin, which every event it causes carries, and names the vault it
 * expects: `$ownerKey` is `user:<id>` or `scope:<key>`, compared byte for byte with the owner of the row.
 *
 * Every method throws {@see VaultAccessDeniedException} for an unknown id, a row of another owner, a person without View
 * access and a trashed item: the same answer for all of them. {@see VaultActionForbiddenException} means that the person
 * can see the item but may not do this.
 *
 * Every write may throw {@see TransientStorageFailure}: another call held the same rows, or a transaction of yours is
 * older than a change of the grants. Nothing was saved. Call again; inside a transaction of yours, repeat all of it.
 *
 * Implemented by the kit only; methods may be added in minor releases.
 */
interface VaultClientItemsInterface
{
    /**
     * The item, which fields hold a value and what the person may do. No value and no file name.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultDecryptionFailedException
     */
    public function view(VaultClientCall $call, string $ownerKey, string $itemId): VaultItemDetailView;

    /**
     * One field value, with the veto, the limits and the audit event of every reveal ({@see VaultFieldRevealer}). Do not
     * call it inside a transaction: a rollback must not undo what the audit listener wrote.
     *
     * @param string $purpose {@see VaultItemRevealedEvent::PURPOSE_REVEAL} or {@see VaultItemRevealedEvent::PURPOSE_COPY}
     *
     * @throws VaultAccessDeniedException
     * @throws VaultRevealRefusedException
     * @throws VaultItemLimitReachedException with the client API on: too many different items (2.10.0)
     * @throws VaultItemLimitUnavailableException with the client API on: the item could not be counted, also inside a
     *                                            transaction of yours (2.10.0)
     * @throws VaultDecryptionFailedException
     * @throws InvalidArgumentException for another purpose
     */
    public function reveal(VaultClientCall $call, string $ownerKey, string $itemId, string $field, string $purpose): VaultRevealedValue;

    /**
     * Creates an item in the person's own vault (`user:<own id>`) or in a scope. The owner's password policy applies.
     *
     * @param array<array-key, mixed> $payload field name => string or list of strings; '' and null mean "not filled"
     * @param array<array-key, mixed> $tagNames
     * @param bool $allowSharedFolder true: the folder may have active grants, which shares the item at once
     *
     * @throws VaultAccessDeniedException also for a folder of another owner
     * @throws VaultActionForbiddenException for a scope the person is in but may not create in
     * @throws VaultInvalidFieldsException
     * @throws VaultItemCreateDeniedException when the host's item limit refuses it
     * @throws VaultMoveSharesItemException
     * @throws TransientStorageFailure
     */
    public function create(
        VaultClientCall $call,
        string $ownerKey,
        VaultItemType $type,
        #[SensitiveParameter]
        string $title,
        #[SensitiveParameter]
        array $payload,
        ?string $folderId = null,
        #[SensitiveParameter]
        array $tagNames = [],
        bool $allowSharedFolder = false,
    ): VaultItemView;

    /**
     * Changes only what the patch sets, all of it or nothing. Title and fields need Edit; folder and tags need the
     * organiser right. The owner's password policy applies to a sent login password.
     *
     * @param string $editToken the {@see VaultItemView::$editToken} the client read
     * @param bool $allowSharedFolder true: the move may put the item in a folder with active grants, which shares it
     *
     * @throws VaultAccessDeniedException also for a target folder of another owner
     * @throws VaultActionForbiddenException
     * @throws VaultInvalidFieldsException
     * @throws VaultItemChangedException when the item was saved since the client read it
     * @throws VaultMoveSharesItemException
     * @throws VaultDecryptionFailedException
     * @throws TransientStorageFailure
     */
    public function patch(VaultClientCall $call, string $ownerKey, string $itemId, string $editToken, VaultItemPatch $patch, bool $allowSharedFolder = false): VaultItemView;

    /**
     * Moves the item to the trash. Repeatable: an item that is already there is returned without an event, for a person
     * who may restore it.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     * @throws TransientStorageFailure
     */
    public function moveToTrash(VaultClientCall $call, string $ownerKey, string $itemId): VaultItemView;

    /**
     * Restores the item into the folder it was in. Repeatable: an active item is returned without an event. A person who
     * may not restore it gets the answer for an unknown item.
     *
     * @param bool $allowSharedFolder true: that folder may have active grants (it may have got them while the item was in
     *                                the trash), which shares the item at once
     *
     * @throws VaultAccessDeniedException
     * @throws VaultMoveSharesItemException
     * @throws TransientStorageFailure
     */
    public function restore(VaultClientCall $call, string $ownerKey, string $itemId, bool $allowSharedFolder = false): VaultItemView;
}
