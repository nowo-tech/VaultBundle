<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\ORM\EntityManagerInterface;
use Generator;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientContextPolicyInterface;
use Nowo\VaultBundle\ClientApi\Contract\VaultClientSharedContextPolicyInterface;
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
use function gc_collect_cycles;
use function in_array;
use function mb_strtolower;
use function min;
use function preg_match;
use function sort;
use function str_contains;
use function usort;

/**
 * What the reading routes of the client API answer (2.10.0): names, dates and rights, never a value. Only
 * {@see VaultClientItems} decrypts, on the server, to say which fields are filled.
 *
 * Two walls stand in front of every row: the vault it belongs to must be one of the context
 * ({@see VaultClientVaults}, and for a colleague's own item `mayOpenSharedFromInContext()` or `mayOpenSharedFrom()`), and the
 * person must have View access.
 * Anything else, an unknown id included, is one and the same {@see VaultAccessDeniedException}.
 *
 * Every question to the application carries the origin of the call. Stateless (FrankenPHP worker mode, kernel reset off).
 *
 * @internal
 */
final readonly class VaultClientReader
{
    /** How many rows of a list one request looks at. A page beyond it is refused, whatever the vault holds. */
    public const MAX_ROWS = 10_000;

    /** Rows in memory at once, each with its encrypted value: a file of 500 kB is 0.9 MB, and twice that on MySQL. */
    private const BLOCK = 25;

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
     * One page of a vault. Pages are counted over the rows this person can see, so neither a short page nor `hasMore` tells
     * about a row the application refuses, and there is no total. The work of a request has an end: {@see self::MAX_ROWS}.
     *
     * @throws VaultAccessDeniedException for a vault, folder or tag that is not one of this person in this context
     *
     * @return array{items: list<array<string, mixed>>, hasMore: bool}
     */
    public function items(VaultClientSession $session, string $vault, ?string $folderId, ?string $tagId, ?VaultItemType $type, #[SensitiveParameter] ?string $search, int $page, int $pageSize): array
    {
        return $this->origins->run($session->call()->origin, function () use ($session, $vault, $folderId, $tagId, $type, $search, $page, $pageSize): array {
            $user  = $session->user();
            $scope = $this->scopeOf($session, $vault);
            if ($vault === VaultClientVaults::SHARED) {
                if ($folderId !== null || $tagId !== null) {
                    // Folders and tags of a colleague's own vault are not shown, so they filter nothing here.
                    throw new VaultAccessDeniedException();
                }
                $rows = $this->listed($session, $vault, null, fn (): array => $this->colleaguesItems($session, $type, $search));
            } elseif ($scope === null) {
                $this->requireOwnFilters($user, $folderId, $tagId);
                $rows = $this->listed($session, $vault, $folderId, fn (): array => $this->items->clientIds($user, null, $folderId, $tagId, $type, $search, self::MAX_ROWS));
            } else {
                $this->requireScopeFilters($session, $scope, $folderId, $tagId);
                $rows = $this->visibleRows($session, $vault, $this->items->clientIds(null, $scope, $folderId, $tagId, $type, $search, self::MAX_ROWS));
            }

            $skip  = ($page - 1) * $pageSize;
            $items = [];
            foreach ($rows as [$item, $permission]) {
                if ($skip > 0) {
                    --$skip;

                    continue;
                }
                if (count($items) === $pageSize) {
                    return ['items' => $items, 'hasMore' => true];
                }
                $items[] = self::row($item, $vault, $permission);
            }

            return ['items' => $items, 'hasMore' => false];
        });
    }

    /**
     * @param bool $mayReveal whether values can be opened in this context at all
     *
     * @throws VaultAccessDeniedException
     *
     * @return array<string, mixed>
     */
    public function item(VaultClientSession $session, string $itemId, bool $mayReveal): array
    {
        $ownerKey = $this->ownerKeyOf($session, $itemId);
        $view     = $this->details->view($session->call(), $ownerKey, $itemId);

        return $this->origins->run($session->call()->origin, function () use ($session, $itemId, $view, $mayReveal): array {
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
                    'reveal'   => $mayReveal && $view->canReveal,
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

            $folders = $scope === null ? $this->folders->findByCreator($user) : $this->scopeItems->visibleFolders($user, $scope, $this->folders->findByScope($scope), $this->visibleScopeItems($session, $scope));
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
            $visible = $scope === null ? null : $this->visibleScopeItems($session, $scope);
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
     * The application's answer about a colleague, asked once per request and person. A policy that knows the context
     * (2.11.0) is asked with the context of the request; without a context the answer is no.
     */
    private function mayOpenFrom(VaultClientSession $session, string $colleague): bool
    {
        if (!$session->colleagues->offsetExists($colleague)) {
            $contexts = $this->contexts;
            $context  = $session->contextKey;
            $session->colleagues->offsetSet($colleague, $contexts instanceof VaultClientSharedContextPolicyInterface
                ? $context !== null && $context !== '' && $contexts->mayOpenSharedFromInContext($session->principal, $colleague, $context)
                : $contexts->mayOpenSharedFrom($session->principal, $colleague));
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
     * What a member who only has grants can see of a scope, for the folders and tags: one item for each folder and each tag
     * in use, not all of them. Null for a member who sees the whole scope.
     *
     * @return list<VaultItem>|null
     */
    private function visibleScopeItems(VaultClientSession $session, string $scope): ?array
    {
        if ($this->guard->resolveScopeAccess($session->user(), $scope)?->baseline instanceof VaultPermission) {
            return null;
        }
        $known  = [];
        $needed = [];
        foreach ($this->visibleRows($session, $scope, $this->items->clientIds(null, $scope, null, null, null, null, self::MAX_ROWS)) as [$item]) {
            $before = count($known);
            $folder = $item->getFolder();
            if ($folder instanceof VaultFolder) {
                $known['folder ' . $folder->getId()] = true;
            }
            foreach ($item->getTags() as $tag) {
                $known['tag ' . $tag->getId()] = true;
            }
            if (count($known) > $before) {
                $needed[] = $item;
            }
        }

        return $needed;
    }

    /**
     * Items other people shared from their own vaults, newest change first: the vault's own list also has shared scope
     * items, which belong to their scope here.
     *
     * @return list<VaultItem>
     */
    private function colleaguesItems(VaultClientSession $session, ?VaultItemType $type, #[SensitiveParameter] ?string $search): array
    {
        $needle = $search === null ? null : mb_strtolower($search);
        $items  = array_filter(
            $this->sharedItems->resolve($session->user()),
            fn (VaultItem $item): bool => (!$type instanceof VaultItemType || $item->getItemType() === $type)
                && ($needle === null || str_contains(mb_strtolower($item->getTitle()), $needle))
                && $this->vaultOf($session, $item) === VaultClientVaults::SHARED,
        );
        usort($items, static fn (VaultItem $a, VaultItem $b): int => [$b->getUpdatedAt(), $a->getId()] <=> [$a->getUpdatedAt(), $b->getId()]);

        return $items;
    }

    /**
     * The personal lists ask the application's list events, as on the web: the question once, the result for every block of
     * rows. A listener may replace the rows or change the result; every row is checked again, and a list made for somebody
     * else is empty here.
     *
     * @param callable(): list<string|VaultItem> $query
     *
     * @return iterable<array{0: VaultItem, 1: VaultPermission}>
     */
    private function listed(VaultClientSession $session, string $vault, ?string $folderId, callable $query): iterable
    {
        $user     = $session->user();
        $origin   = $this->origins->current();
        $question = new VaultItemListQueryEvent($user, $user, $folderId, false, $vault === VaultClientVaults::SHARED, $this->refs->resolve(...), $origin);
        $this->eventDispatcher->dispatch($question, VaultEvents::ITEM_LIST_QUERY);
        $subject = VaultUserRefs::toUser($question->getListSubjectRef()) ?? $user;
        $source  = match (true) {
            $question->hasOverride()                  => $question->getOverrideItems(),
            VaultOwner::user($user)->isUser($subject) => $query(),
            default                                   => [],
        };

        return $this->visibleRows($session, $vault, $source, function (array $items) use ($user, $origin): array {
            $result = new VaultItemListResultEvent($user, $items, count($items), $origin);
            $this->eventDispatcher->dispatch($result, VaultEvents::ITEM_LIST_RESULT);

            return $result->getItems();
        });
    }

    /**
     * The rows of a list this person may see now, in order, each once. It reads blocks of a fixed size from the start, so
     * the same rows make the same pages whatever the page size, and it stops after {@see self::MAX_ROWS} rows.
     *
     * Every row is checked again, whatever the query, a listener or the collation of a column let through.
     *
     * @param list<string|VaultItem> $source the ids of the rows, or the rows themselves where somebody has loaded them
     * @param (callable(list<VaultItem>): list<VaultItem>)|null $listener what the application makes of a block
     *
     * @return Generator<int, array{0: VaultItem, 1: VaultPermission}>
     */
    private function visibleRows(VaultClientSession $session, string $vault, array $source, ?callable $listener = null): Generator
    {
        $seen = [];
        // One empty block for an empty list: the application may still add rows.
        for ($offset = 0, $end = min(count($source), self::MAX_ROWS); $offset === 0 || $offset < $end; $offset += self::BLOCK) {
            // An item holds its encrypted value, a file included, and refers to its tags, which refer to it: without this
            // PHP keeps every block, and those of earlier requests of a worker, until it happens to look for such cycles.
            gc_collect_cycles();
            $block       = $this->load(array_slice($source, $offset, min(self::BLOCK, $end - $offset)));
            $rows        = $listener === null ? $block : $listener($block);
            $rows        = array_values(array_filter($rows, fn (VaultItem $item): bool => !$item->isDeleted() && $this->vaultOf($session, $item) === $vault));
            $permissions = $this->guard->resolvePermissionMap($session->user(), $rows);
            foreach ($rows as $item) {
                $permission = $permissions[$item->getId()] ?? null;
                if ($permission instanceof VaultPermission && !isset($seen[$item->getId()])) {
                    $seen[$item->getId()] = true;
                    yield [$item, $permission];
                }
            }
            foreach ($block as $item) {
                $this->entityManager->detach($item);
            }
            $block = $rows = $permissions = [];
            unset($item, $permission);
        }
    }

    /**
     * @param list<string|VaultItem> $rows
     *
     * @return list<VaultItem>
     */
    private function load(array $rows): array
    {
        $items = [];
        $ids   = [];
        foreach ($rows as $row) {
            if ($row instanceof VaultItem) {
                $items[] = $row;
            } else {
                $ids[] = $row;
            }
        }

        return $ids === [] ? $items : $this->items->clientItems($ids);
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
     * @throws VaultAccessDeniedException
     */
    private function requireScopeFilters(VaultClientSession $session, string $scope, ?string $folderId, ?string $tagId): void
    {
        if ($folderId === null && $tagId === null) {
            return;
        }

        $user    = $session->user();
        $key     = self::ownerKey($user, $scope);
        $visible = $this->visibleScopeItems($session, $scope);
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
