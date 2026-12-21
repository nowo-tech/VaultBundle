<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Nowo\VaultBundle\Doctrine\VaultWriteUnit;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Internal\HiddenInput;
use Nowo\VaultBundle\Internal\VaultClientInput;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Internal\VaultClientServiceTrait;
use Nowo\VaultBundle\Internal\VaultViews;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\Support\VaultUserRefResolver;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\View\VaultFolderView;
use SensitiveParameter;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * The vault's {@see VaultClientFoldersInterface} (2.9.0) over the services the vault pages use. Stateless (FrankenPHP
 * worker mode, kernel reset off).
 */
final readonly class VaultClientFolders implements VaultClientFoldersInterface
{
    use VaultClientServiceTrait;

    /**
     * @param EntityManagerInterface $entityManager the vault's private manager (exact-id lookups)
     */
    public function __construct(
        private VaultFolderService $folders,
        private VaultTrashService $trash,
        private VaultAccessGuard $guard,
        private VaultUserRefResolver $refs,
        private VaultUserReferenceResolverInterface $references,
        private EntityManagerInterface $entityManager,
        private VaultClientOriginStack $origins,
        private ?VaultWriteUnit $writeUnit = null,
        private ?VaultScopeItemLister $scopeItems = null,
    ) {
    }

    public function create(VaultClientCall $call, string $ownerKey, #[SensitiveParameter] string $name, ?string $parentId = null): VaultFolderView
    {
        $input = new HiddenInput(['name' => $name]);

        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $input, $parentId): VaultFolderView {
            $owner = $this->targetVault($user, $ownerKey);
            VaultClientInput::text('name', $input->values()['name'], VaultFolderCommandsInterface::MAX_NAME_LENGTH);

            return $this->inUnit(function () use ($user, $owner, $input, $parentId): VaultFolderView {
                $parent = $parentId === null ? null : $this->usableFolder($user, $owner, $this->lockedFolder($parentId), $this->scopeItems);
                $scope  = $owner->getScope();
                $name   = $input->values()['name'];

                return VaultViews::folder($scope === null
                    ? $this->folders->create($name, $user, $parent)
                    : $this->folders->createInScope($user, $name, $scope, $parent));
            });
        });
    }

    public function rename(VaultClientCall $call, string $ownerKey, string $folderId, #[SensitiveParameter] string $name): VaultFolderView
    {
        $input = new HiddenInput(['name' => $name]);

        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $folderId, $input): VaultFolderView {
            $check = function (bool $lock) use ($user, $ownerKey, $folderId): VaultFolder {
                $folder = $this->visibleFolder($user, $ownerKey, $folderId, $lock);
                self::mustBeAllowed($this->guard->canAccessFolder($user, $folder, VaultAccessAction::Edit) && $this->guard->canOrganiseFolder($user, $folder));

                return $folder;
            };
            $check(false);
            VaultClientInput::text('name', $input->values()['name'], VaultFolderCommandsInterface::MAX_NAME_LENGTH);

            return $this->inUnit(fn (): VaultFolderView => VaultViews::folder($this->folders->rename($check(true), $input->values()['name'], $user)));
        });
    }

    public function moveToTrash(VaultClientCall $call, string $ownerKey, string $folderId): int
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $folderId): int {
            $check = function (bool $lock) use ($user, $ownerKey, $folderId): VaultFolder {
                $folder = $this->visibleFolder($user, $ownerKey, $folderId, $lock, allowTrashed: true);
                if ($folder->isDeleted()) {
                    $this->mustRestore($user, $folder);
                } else {
                    self::mustBeAllowed($this->guard->canAccessFolder($user, $folder, VaultAccessAction::Delete));
                }

                return $folder;
            };
            $check(false);

            return $this->inUnit(function () use ($user, $check): int {
                $folder = $check(true);

                return $folder->isDeleted() ? 0 : $this->trash->moveFolderToTrash($folder, $user);
            });
        });
    }

    public function restore(VaultClientCall $call, string $ownerKey, string $folderId): VaultFolderView
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $folderId): VaultFolderView {
            $this->mustRestore($user, $this->visibleFolder($user, $ownerKey, $folderId, false, allowTrashed: true));

            return $this->inUnit(function () use ($user, $ownerKey, $folderId): VaultFolderView {
                $folder = $this->visibleFolder($user, $ownerKey, $folderId, true, allowTrashed: true);
                $this->mustRestore($user, $folder);
                if ($folder->isDeleted()) {
                    $this->trash->restoreFolder($folder, $user);
                }

                return VaultViews::folder($folder);
            });
        });
    }

    /**
     * @throws VaultAccessDeniedException the answer for an unknown folder
     */
    private function mustRestore(UserInterface $user, VaultFolder $folder): void
    {
        if (!$this->guard->canAccessFolder($user, $folder, VaultAccessAction::Restore)) {
            throw new VaultAccessDeniedException();
        }
    }
}
