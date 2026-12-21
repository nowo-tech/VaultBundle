<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultActionForbiddenException;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Service\VaultAccessGuard;
use Nowo\VaultBundle\Service\VaultScopeItemLister;
use Nowo\VaultBundle\Support\UserIdResolver;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Symfony\Component\Security\Core\User\UserInterface;

use function str_starts_with;
use function strlen;
use function substr;

/**
 * Shared steps of the client services (2.9.0): the origin of the call, the expected owner key and the two kinds of
 * refusal. Every write checks twice: once before it waits for a lock, and again on the locked rows.
 *
 * Refusals: an unknown id, a row of another owner, no View access and (unless asked for) a trashed row all give the same
 * {@see VaultAccessDeniedException}. {@see VaultActionForbiddenException} only follows a granted View.
 *
 * Requires the using class to declare what {@see VaultCommandsTrait} needs, {@see VaultAccessGuard} `$guard`,
 * {@see EntityManagerInterface} `$entityManager` and {@see VaultClientOriginStack} `$origins`.
 *
 * @internal
 */
trait VaultClientServiceTrait
{
    use VaultCommandsTrait;

    /**
     * Runs the operation with the origin of the call and the user it acts for.
     *
     * @template T
     *
     * @param callable(UserInterface): T $operation
     *
     * @return T
     */
    private function forClient(VaultClientCall $call, callable $operation): mixed
    {
        return $this->origins->run($call->origin, fn (): mixed => $operation($this->actor($call->actor)));
    }

    /**
     * The item with exactly this id and owner key, when the user may View it.
     *
     * @param list<string> $folderIds folders whose grants the caller also reads
     *
     * @throws VaultAccessDeniedException otherwise
     */
    private function visibleItem(UserInterface $user, string $ownerKey, string $itemId, bool $lock, bool $allowTrashed = false, array $folderIds = []): VaultItem
    {
        $item = VaultRowLock::find($this->entityManager, VaultItem::class, $itemId, $lock);
        if (!$item instanceof VaultItem || $item->getOwner()->key() !== $ownerKey) {
            throw new VaultAccessDeniedException();
        }
        if ($lock) {
            $folder = $item->getFolder();
            VaultRowLock::refreshGrants($this->entityManager, $itemId, $folder instanceof VaultFolder ? [$folder->getId(), ...$folderIds] : $folderIds);
        }
        if (!$this->guard->canAccessItem($user, $item, VaultAccessAction::View) || (!$allowTrashed && $item->isDeleted())) {
            throw new VaultAccessDeniedException();
        }

        return $item;
    }

    /**
     * The folder with exactly this id and owner key, when the user may View it.
     *
     * @throws VaultAccessDeniedException otherwise
     */
    private function visibleFolder(UserInterface $user, string $ownerKey, string $folderId, bool $lock, bool $allowTrashed = false): VaultFolder
    {
        $folder = VaultRowLock::find($this->entityManager, VaultFolder::class, $folderId, $lock);
        if (!$folder instanceof VaultFolder || $folder->getOwner()->key() !== $ownerKey) {
            throw new VaultAccessDeniedException();
        }
        if ($lock) {
            VaultRowLock::refreshGrants($this->entityManager, null, [$folderId]);
        }
        if (!$this->guard->canAccessFolder($user, $folder, VaultAccessAction::View) || (!$allowTrashed && $folder->isDeleted())) {
            throw new VaultAccessDeniedException();
        }

        return $folder;
    }

    /**
     * The folder a new row goes to, locked, with its grants as they are now; null for an unknown id.
     */
    private function lockedFolder(string $folderId): ?VaultFolder
    {
        $folder = VaultRowLock::find($this->entityManager, VaultFolder::class, $folderId);
        if ($folder instanceof VaultFolder) {
            VaultRowLock::refreshGrants($this->entityManager, null, [$folderId]);
        }

        return $folder;
    }

    /**
     * @throws VaultActionForbiddenException when a person who can see the row may not do this
     */
    private static function mustBeAllowed(bool $allowed): void
    {
        if (!$allowed) {
            throw new VaultActionForbiddenException();
        }
    }

    /**
     * The vault a new row goes to: the user's own, or a scope where the user may create.
     *
     * @throws VaultAccessDeniedException for the vault of another person, an unknown scope or a scope the user is not in
     * @throws VaultActionForbiddenException for a scope the user is in but may not create in
     */
    private function targetVault(UserInterface $user, string $ownerKey): VaultOwner
    {
        $own = VaultOwner::user($user);
        if (UserIdResolver::getId($user) !== null && $own->key() === $ownerKey) {
            return $own;
        }

        $scope  = str_starts_with($ownerKey, 'scope:') ? substr($ownerKey, strlen('scope:')) : '';
        $access = VaultOwner::isValidScope($scope) ? $this->guard->resolveScopeAccess($user, $scope) : null;
        if (!$access instanceof VaultScopeAccess) {
            throw new VaultAccessDeniedException();
        }
        self::mustBeAllowed($access->create);

        return VaultOwner::scope($scope);
    }

    /**
     * The folder a row may be put in: active, of the same owner and, in a scope, one the user can choose on the page
     * (audit YF-L3). One answer for every other id.
     *
     * @throws VaultAccessDeniedException
     */
    private function usableFolder(UserInterface $user, VaultOwner $owner, ?VaultFolder $folder, ?VaultScopeItemLister $scopeItems): VaultFolder
    {
        if (!$folder instanceof VaultFolder || $folder->isDeleted() || !$folder->getOwner()->equals($owner)) {
            throw new VaultAccessDeniedException();
        }
        $scope = $owner->getScope();
        if ($scope !== null && (!$scopeItems instanceof VaultScopeItemLister || $scopeItems->visibleFolders($user, $scope, [$folder]) === [])) {
            throw new VaultAccessDeniedException();
        }

        return $folder;
    }
}
