<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use DateTimeImmutable;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Exception\VaultGrantRefusedException;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\View\VaultGrantView;

/**
 * Grants on items for an API client (2.9.0): the same rules for the origin, the expected owner key, the two refusals and
 * {@see TransientStorageFailure} (nothing saved, call again) as {@see VaultClientItemsInterface}. `$ownerKey` is the
 * owner of the **item**. Items only: a grant on a folder is refused like an unknown one.
 *
 * Implemented by the kit only; methods may be added in minor releases.
 */
interface VaultClientGrantsInterface
{
    /**
     * The grants of an active item, expired ones included, for a person who may Share it.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     *
     * @return list<VaultGrantView>
     */
    public function listForItem(VaultClientCall $call, string $ownerKey, string $itemId): array;

    /**
     * Grants access to an active item, or changes the grantee's grant, with every sharing rule of
     * {@see VaultGrantCommandsInterface::grant()}.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     * @throws VaultGrantRefusedException when a sharing rule refuses the grantee, the permission or the expiry
     * @throws TransientStorageFailure
     */
    public function grantItem(
        VaultClientCall $call,
        string $ownerKey,
        string $itemId,
        GranteeType $granteeType,
        string $granteeId,
        VaultPermission $permission,
        ?DateTimeImmutable $expiresAt = null,
    ): VaultGrantView;

    /**
     * Revokes a grant on an active item.
     *
     * @throws VaultAccessDeniedException
     * @throws VaultActionForbiddenException
     * @throws TransientStorageFailure
     *
     * @return bool false when somebody else revoked it meanwhile
     */
    public function revoke(VaultClientCall $call, string $ownerKey, string $grantId): bool;
}
