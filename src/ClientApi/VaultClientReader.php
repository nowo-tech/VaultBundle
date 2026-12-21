<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Model\VaultClientVaults;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Entity\VaultTag;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultItemListQueryEvent;
use Nowo\VaultBundle\Event\VaultItemListResultEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Internal\VaultRowLock;
use Nowo\VaultBundle\Port\VaultAccessCheckerGate;
use Nowo\VaultBundle\Repository\DoctrineOrmVaultItemRepository;
use Nowo\VaultBundle\Repository\VaultFolderRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultGrantRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultScopeFolderRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultScopeTagRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultTagRepositoryInterface;
use Nowo\VaultBundle\Security\VaultScopeAccess;
use Nowo\VaultBundle\Service\VaultAccessGuard;
use Nowo\VaultBundle\Service\VaultClientItems;
use Nowo\VaultBundle\Service\VaultScopeItemLister;
use Nowo\VaultBundle\Service\VaultSharedItemResolver;
use Nowo\VaultBundle\Support\VaultUserRefResolver;
use Nowo\VaultBundle\Support\VaultUserRefs;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use SensitiveParameter;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

use function array_filter;
use function array_map;
use function array_slice;
use function array_values;
use function count;
use function in_array;
use function mb_strtolower;
use function preg_match;
use function sort;
use function str_contains;
use function usort;

/**
 * What the reading routes of the client API answer (2.10.0): names, dates and rights, never a value. Only
 * {@see VaultClientItems} decrypts, on the server, to say which fields are filled.
 *
 * Two walls stand in front of every row: the vault it belongs to must be one of the context
 * ({@see VaultClientVaults}, and for a colleague's own item `mayOpenSharedFrom()`), and the person must have View access.
 * Anything else, an unknown id included, is one and the same {@see VaultAccessDeniedException}.
 *
 * Every question to the application carries the origin of the call. Stateless (FrankenPHP worker mode, kernel reset off).
 *
 * @internal
 */
final readonly class VaultClientReader
{
    private const ID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';

    /**
     * @param EntityManagerInterface $entityManager the vault's private manager
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private DoctrineOrmVaultItemRepository $items,
        private VaultFolderRepositoryInterface&VaultScopeFolderRepositoryInterface $folders,
        private VaultTagRepositoryInterface&VaultScopeTagRepositoryInterface $tags,
        private VaultGrantRepositoryInterface $grants,
        private VaultSharedItemResolver $sharedItems,
        private VaultScopeItemLister $scopeItems,
        private VaultAccessGuard $guard,
        private VaultAccessCheckerGate $access,
        private VaultClientContextPolicyInterface $contexts,
        private VaultClientItems $details,
        private VaultUserRefResolver $refs,
        private VaultClientOriginStack $origins,
        private EventDispatcherInterface $eventDispatcher,
    ) {
    }

    public static function isId(string $id): bool
    {
        return preg_match(self::ID_PATTERN, $id) === 1;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function vaults(VaultClientSession $session): array
    {
        return $this->origins->run($session->call()->origin, function () use ($session): array {
            $user    = $session->user();
            $allowed = $session->vaults();
            $create  = $this->access->canCreate($user);
            $vaults  = [];
            if ($allowed->personal) {
                $vaults[] = ['key' => VaultClientVaults::PERSONAL, 'kind' => 'personal', 'label' => $allowed->personalLabel, 'can' => ['create' => $create]];
            }
            if ($allowed->shared) {
                $vaults[] = ['key' => VaultClientVaults::SHARED, 'kind' => 'shared', 'label' => $allowed->sharedLabel, 'can' => ['create' => false]];
            }
            foreach ($allowed->scopes as $key => $label) {
                $access = $this->guard->resolveScopeAccess($user, (string) $key);
                if ($access instanceof VaultScopeAccess) {
                    $vaults[] = ['key' => (string) $key, 'kind' => 'scope', 'label' => $label, 'can' => ['create' => $create && $access->create]];
                }
            }

            return $vaults;
        });
    }

    /**
     * One page of a vault. Rows the application refuses are left out, so a page can be shorter than asked, and there is no
     * total.
     *
     * @throws VaultAccessDeniedException for a vault, folder or tag that is not one of this person in this context
     *
     * @return array{items: list<array<string, mixed>>, hasMore: bool}
     */
    public function items(VaultClientSession $session, string $vault, ?string $folderId, ?string $tagId, ?VaultItemType $type, #[SensitiveParameter] ?string $search, int $page, int $pageSize): array
    {
        return $this->origins->run($session->call()->origin, function () use ($session, $vault, $folderId, $tagId, $type, $search, $page, $pageSize): array {
            $user   = $session->user();
            $offset = ($page - 1) * $pageSize;
            $scope  = $this->scopeOf($session, $vault);
            if ($vault === VaultClientVaults::SHARED) {
                if ($folderId !== null || $tagId !== null) {
                    // Folders and tags of a colleague's own vault are not shown, so they filter nothing here.
                    throw new VaultAccessDeniedException();
                }
                $rows = $this->listed($user, true, null, fn (): array => $this->colleaguesItems($session, $type, $search, $offset, $pageSize + 1));
            } elseif ($scope === null) {
                $this->requireOwnFilters($user, $folderId, $tagId);
                $rows = $this->listed($user, false, $folderId, fn (): array => $this->items->clientPage($user, null, null, $folderId, $tagId, $type, $search, $offset, $pageSize + 1));
            } else {
                $visible = $this->visibleScopeItems($user, $scope);
                $this->requireScopeFilters($user, $scope, $folderId, $tagId, $visible);
                $rows = $this->items->clientPage(null, $scope, $visible === null ? null : array_map(static fn (VaultItem $item): string => $item->getId(), $visible), $folderId, $tagId, $type, $search, $offset, $pageSize + 1);
            }

            $hasMore = count($rows) > $pageSize;
            // Checked again row by row, whatever the query, a listener or the collation of a column let through.
            $rows        = array_values(array_filter(array_slice($rows, 0, $pageSize), fn (VaultItem $item): bool => !$item->isDeleted() && $this->vaultOf($session, $item) === $vault));
            $permissions = $this->guard->resolvePermissionMap($user, $rows);
            $items       = [];
            foreach ($rows as $item) {
                $permission = $permissions[$item->getId()] ?? null;
                if ($permission instanceof VaultPermission) {
                    $items[] = self::row($item, $vault, $permission);
                }
            }

            return ['items' => $items, 'hasMore' => $hasMore];
        });
    }

    /**
     * @throws VaultAccessDeniedException
     *
     * @return array<string, mixed>
     */
    public function item(VaultClientSession $session, string $itemId): array
    {
        $ownerKey = $this->ownerKeyOf($session, $itemId);
        $view     = $this->details->view($session->call(), $ownerKey, $itemId);

        return $this->origins->run($session->call()->origin, function () use ($session, $itemId, $view): array {
            $item       = VaultRowLock::find($this->entityManager, VaultItem::class, $itemId, false);
            $vault      = $item instanceof VaultItem ? $this->vaultOf($session, $item) : null;
            $permission = $item instanceof VaultItem ? $this->guard->resolvePermissionMap($session->user(), [$item])[$itemId] ?? null : null;
            if (!$item instanceof VaultItem || $vault === null || !$permission instanceof VaultPermission) {
                throw new VaultAccessDeniedException();
            }

            return self::row($item, $vault, $permission) + [
                'editToken'       => $view->item->editToken,
                'secretChangedAt' => self::date($view->item->secretChangedAt),
                'fields'          => $view->fields,
                'attachment'      => ['filled' => $view->attachmentBytesRounded !== null, 'approxBytes' => $view->attachmentBytesRounded],
                'can'             => [
                    'reveal'   => $view->canReveal,
                    'edit'     => $view->canEdit,
                    'organise' => $view->canOrganise,
                    'trash'    => $view->canTrash,
                    'share'    => $view->canShare,
                ],
            ];
        });
    }

    /**
     * The owner key of an item this context may reach; the services that act on the item compare it again.
     *
     * @throws VaultAccessDeniedException
     */
    public function ownerKeyOf(VaultClientSession $session, string $itemId): string
    {
        return $this->origins->run($session->call()->origin, function () use ($session, $itemId): string {
            $item = self::isId($itemId) ? VaultRowLock::find($this->entityManager, VaultItem::class, $itemId, false) : null;
            if (!$item instanceof VaultItem || $this->vaultOf($session, $item) === null) {
                throw new VaultAccessDeniedException();
            }

            return $item->getOwner()->key();
        });
    }

    /**
     * @throws VaultAccessDeniedException
     *
     * @return list<array<string, mixed>>
     */
    public function folders(VaultClientSession $session, string $vault): array
    {
        return $this->origins->run($session->call()->origin, function () use ($session, $vault): array {
            $user  = $session->user();
            $scope = $this->scopeOf($session, $vault);
            if ($vault === VaultClientVaults::SHARED) {
                return [];
            }

            $folders = $scope === null ? $this->folders->findByCreator($user) : $this->scopeItems->visibleFolders($user, $scope, $this->folders->findByScope($scope));
            $folders = array_filter($folders, static fn (VaultFolder $folder): bool => !$folder->isDeleted() && $folder->getOwner()->key() === self::ownerKey($user, $scope));
            $rights  = $this->guard->resolveFolderRights($user, array_values($folders));
            $folders = array_values(array_filter($folders, static fn (VaultFolder $folder): bool => $rights[$folder->getId()]['view']));
            $ids     = array_map(static fn (VaultFolder $folder): string => $folder->getId(), $folders);
            $shared  = $this->grants->countByResources(VaultResourceType::Folder, $ids);

            return array_map(static function (VaultFolder $folder) use ($ids, $shared, $rights): array {
                $id     = $folder->getId();
                $parent = $folder->getParent()?->getId();

                return [
                    'id'   => $id,
                    'name' => $folder->getName(),
                    // A parent this person cannot see is not named.
                    'parentId' => in_array($parent, $ids, true) ? $parent : null,
                    'shared'   => ($shared[$id] ?? 0) > 0,
                    'can'      => ['organise' => $rights[$id]['organise'], 'trash' => $rights[$id]['trash']],
                ];
            }, $folders);
        });
    }

    /**
     * @throws VaultAccessDeniedException
     *
     * @return list<array{id: string, name: string}>
     */
    public function tags(VaultClientSession $session, string $vault): array
    {
        return $this->origins->run($session->call()->origin, function () use ($session, $vault): array {
            $user  = $session->user();
            $scope = $this->scopeOf($session, $vault);
            if ($vault === VaultClientVaults::SHARED) {
                return [];
            }

            $tags    = $scope === null ? $this->tags->findByCreator($user) : $this->tags->findByScope($scope);
            $visible = $scope === null ? null : $this->visibleScopeItems($user, $scope);
            $tags    = array_filter($tags, static fn (VaultTag $tag): bool => $tag->getOwner()->key() === self::ownerKey($user, $scope) && ($visible === null || self::isUsed($tag->getId(), $visible)));

            return array_values(array_map(static fn (VaultTag $tag): array => ['id' => $tag->getId(), 'name' => $tag->getName()], $tags));
        });
    }

    /**
     * The vault of the context an item belongs to, or null when the context cannot reach it.
     */
    private function vaultOf(VaultClientSession $session, VaultItem $item): ?string
    {
        $vaults = $session->vaults();
        $owner  = $item->getOwner();
        $scope  = $owner->getScope();
        if ($scope !== null) {
            return $vaults->hasScope($scope) ? $scope : null;
        }
        if ($owner->isUser($session->user())) {
            return $vaults->personal ? VaultClientVaults::PERSONAL : null;
        }

        $colleague = $item->getCreatorId();

        return $vaults->shared && $colleague !== null && $colleague !== '' && $this->mayOpenFrom($session, $colleague) ? VaultClientVaults::SHARED : null;
    }

    /**
     * The application's answer about a colleague, asked once per request and person.
     */
    private function mayOpenFrom(VaultClientSession $session, string $colleague): bool
    {
        if (!$session->colleagues->offsetExists($colleague)) {
            $session->colleagues->offsetSet($colleague, $this->contexts->mayOpenSharedFrom($session->principal, $colleague));
        }

        return $session->colleagues->offsetGet($colleague) === true;
    }

    /**
     * The scope of a vault key, or null for the two personal ones.
     *
     * @throws VaultAccessDeniedException when the vault is not one of the context, or the person is not in the scope
     */
    private function scopeOf(VaultClientSession $session, string $vault): ?string
    {
        $vaults = $session->vaults();
        if (($vault === VaultClientVaults::PERSONAL && $vaults->personal) || ($vault === VaultClientVaults::SHARED && $vaults->shared)) {
            return null;
        }
        if (!$vaults->hasScope($vault) || !$this->guard->resolveScopeAccess($session->user(), $vault) instanceof VaultScopeAccess) {
            throw new VaultAccessDeniedException();
        }

        return $vault;
    }

    /**
     * The items of a member who only has grants; null for a member who sees the whole scope.
     *
     * @return list<VaultItem>|null
     */
    private function visibleScopeItems(UserInterface $user, string $scope): ?array
    {
        if ($this->guard->resolveScopeAccess($user, $scope)?->baseline instanceof VaultPermission) {
            return null;
        }
        $all = $this->items->findActiveByScope($scope);
        $map = $this->guard->resolvePermissionMap($user, $all);

        return array_values(array_filter($all, static fn (VaultItem $item): bool => ($map[$item->getId()] ?? null) instanceof VaultPermission));
    }

    /**
     * Items other people shared from their own vaults: the vault's own list also has shared scope items, which belong to
     * their scope here.
     *
     * @return list<VaultItem>
     */
    private function colleaguesItems(VaultClientSession $session, ?VaultItemType $type, #[SensitiveParameter] ?string $search, int $offset, int $limit): array
    {
        $needle = $search === null ? null : mb_strtolower($search);
        $items  = array_filter(
            $this->sharedItems->resolve($session->user()),
            fn (VaultItem $item): bool => (!$type instanceof VaultItemType || $item->getItemType() === $type)
                && ($needle === null || str_contains(mb_strtolower($item->getTitle()), $needle))
                && $this->vaultOf($session, $item) === VaultClientVaults::SHARED,
        );
        usort($items, static fn (VaultItem $a, VaultItem $b): int => [$b->getUpdatedAt(), $a->getId()] <=> [$a->getUpdatedAt(), $b->getId()]);

        return array_slice($items, $offset, $limit);
    }

    /**
     * The personal lists ask the application's list events, as on the web. A listener may replace the rows or change the
     * result; the caller checks every row again, and a list made for somebody else is empty here.
     *
     * @param callable(): list<VaultItem> $query
     *
     * @return list<VaultItem>
     */
    private function listed(UserInterface $user, bool $shared, ?string $folderId, callable $query): array
    {
        $origin   = $this->origins->current();
        $question = new VaultItemListQueryEvent($user, $user, $folderId, false, $shared, $this->refs->resolve(...), $origin);
        $this->eventDispatcher->dispatch($question, VaultEvents::ITEM_LIST_QUERY);
        $subject = VaultUserRefs::toUser($question->getListSubjectRef()) ?? $user;
        $items   = match (true) {
            $question->hasOverride()                  => $question->getOverrideItems(),
            VaultOwner::user($user)->isUser($subject) => $query(),
            default                                   => [],
        };

        $result = new VaultItemListResultEvent($user, $items, count($items), $origin);
        $this->eventDispatcher->dispatch($result, VaultEvents::ITEM_LIST_RESULT);

        return $result->getItems();
    }

    /**
     * @throws VaultAccessDeniedException
     */
    private function requireOwnFilters(UserInterface $user, ?string $folderId, ?string $tagId): void
    {
        $own = self::ownerKey($user, null);
        if ($folderId !== null && $this->activeFolder($folderId)->getOwner()->key() !== $own) {
            throw new VaultAccessDeniedException();
        }
        if ($tagId !== null && $this->tag($tagId)->getOwner()->key() !== $own) {
            throw new VaultAccessDeniedException();
        }
    }

    /**
     * @param list<VaultItem>|null $visible
     *
     * @throws VaultAccessDeniedException
     */
    private function requireScopeFilters(UserInterface $user, string $scope, ?string $folderId, ?string $tagId, ?array $visible): void
    {
        $key = self::ownerKey($user, $scope);
        if ($folderId !== null) {
            $folder = $this->activeFolder($folderId);
            if ($folder->getOwner()->key() !== $key || $this->scopeItems->visibleFolders($user, $scope, [$folder], $visible) === []) {
                throw new VaultAccessDeniedException();
            }
        }
        if ($tagId !== null && ($this->tag($tagId)->getOwner()->key() !== $key || ($visible !== null && !self::isUsed($tagId, $visible)))) {
            throw new VaultAccessDeniedException();
        }
    }

    private function activeFolder(string $folderId): VaultFolder
    {
        $folder = self::isId($folderId) ? $this->folders->findById($folderId) : null;
        if (!$folder instanceof VaultFolder || $folder->isDeleted()) {
            throw new VaultAccessDeniedException();
        }

        return $folder;
    }

    private function tag(string $tagId): VaultTag
    {
        return (self::isId($tagId) ? $this->tags->findById($tagId) : null) ?? throw new VaultAccessDeniedException();
    }

    /**
     * @param list<VaultItem> $items
     */
    private static function isUsed(string $tagId, array $items): bool
    {
        foreach ($items as $item) {
            foreach ($item->getTags() as $tag) {
                if ($tag->getId() === $tagId) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function ownerKey(UserInterface $user, ?string $scope): string
    {
        return ($scope === null ? VaultOwner::user($user) : VaultOwner::scope($scope))->key();
    }

    /**
     * What a list shows of an item. A colleague's folder and tags are how that person keeps their own vault, so they are
     * left out.
     *
     * @return array<string, mixed>
     */
    private static function row(VaultItem $item, string $vault, VaultPermission $permission): array
    {
        $foreign = $vault === VaultClientVaults::SHARED;
        $folder  = $item->getFolder();
        $tags    = $foreign ? [] : array_values(array_map(static fn (VaultTag $tag): string => $tag->getName(), $item->getTags()->toArray()));
        sort($tags);

        return [
            'id'         => $item->getId(),
            'vault'      => $vault,
            'type'       => $item->getItemType()->value,
            'title'      => $item->getTitle(),
            'folderId'   => !$foreign && $folder instanceof VaultFolder && $folder->getOwner()->equals($item->getOwner()) ? $folder->getId() : null,
            'tags'       => $tags,
            'updatedAt'  => self::date($item->getUpdatedAt()),
            'deletedAt'  => null,
            'permission' => $permission->value,
        ];
    }

    private static function date(?DateTimeImmutable $date): ?string
    {
        return $date?->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
