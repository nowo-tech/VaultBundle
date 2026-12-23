<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use InvalidArgumentException;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\ClientApi\VaultClientItemLimiter;
use Nowo\VaultBundle\Doctrine\VaultWriteUnit;
use Nowo\VaultBundle\Dto\VaultItemFormData;
use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Dto\VaultPasswordPolicy;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Event\VaultItemRevealedEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultDecryptionFailedException;
use Nowo\VaultBundle\Exception\VaultInvalidFieldsException;
use Nowo\VaultBundle\Exception\VaultItemChangedException;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Internal\HiddenInput;
use Nowo\VaultBundle\Internal\VaultClientInput;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Internal\VaultClientServiceTrait;
use Nowo\VaultBundle\Internal\VaultRowLock;
use Nowo\VaultBundle\Internal\VaultViews;
use Nowo\VaultBundle\Security\VaultPasswordPolicyResolverInterface;
use Nowo\VaultBundle\Security\VaultPayloadCryptographerInterface;
use Nowo\VaultBundle\Support\UserIdResolver;
use Nowo\VaultBundle\Support\VaultItemEditToken;
use Nowo\VaultBundle\Support\VaultPasswordRules;
use Nowo\VaultBundle\Support\VaultRevealedValue;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\Support\VaultUserRefResolver;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\ValueObject\VaultOwner;
use Nowo\VaultBundle\View\VaultItemDetailView;
use Nowo\VaultBundle\View\VaultItemView;
use Psr\Clock\ClockInterface;
use SensitiveParameter;
use Symfony\Component\Security\Core\User\UserInterface;
use Throwable;

use function array_filter;
use function array_replace;
use function base64_decode;
use function ceil;
use function hash_equals;
use function in_array;
use function is_array;
use function is_scalar;
use function is_string;
use function strlen;

/**
 * The vault's {@see VaultClientItemsInterface} (2.9.0) over the services the vault pages use. Stateless (FrankenPHP worker
 * mode, kernel reset off): the origin lives in {@see VaultClientOriginStack} only while a call runs.
 */
final readonly class VaultClientItems implements VaultClientItemsInterface
{
    use VaultClientServiceTrait;

    /**
     * @param EntityManagerInterface $entityManager the vault's private manager (exact-id lookups)
     */
    public function __construct(
        private VaultItemCreator $creator,
        private VaultItemUpdater $updater,
        private VaultTagService $tags,
        private VaultTrashService $trash,
        private VaultGrantService $grants,
        private VaultFieldRevealer $revealer,
        private VaultPayloadCryptographerInterface $cryptographer,
        private VaultAccessGuard $guard,
        private VaultUserRefResolver $refs,
        private VaultUserReferenceResolverInterface $references,
        private EntityManagerInterface $entityManager,
        private VaultClientOriginStack $origins,
        private ?VaultWriteUnit $writeUnit = null,
        private ?VaultScopeItemLister $scopeItems = null,
        private ?VaultPasswordPolicyResolverInterface $passwordPolicies = null,
        private ?ClockInterface $clock = null,
        /** 2.10.0: the exact item limit of the client API, only when the API is on. */
        private ?VaultClientItemLimiter $itemLimiter = null,
    ) {
    }

    public function view(VaultClientCall $call, string $ownerKey, string $itemId): VaultItemDetailView
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId): VaultItemDetailView {
            $item = $this->visibleItem($user, $ownerKey, $itemId, false);
            $type = $item->getItemType();

            try {
                $payload = $this->cryptographer->decrypt($item->getCiphertext());
            } catch (Throwable) {
                // Without the previous exception: it may hold a part of the content.
                throw new VaultDecryptionFailedException();
            }

            $secret = VaultItemFormData::secretPayloadFields($type);
            $fields = [];
            foreach (VaultItemFormData::payloadFields($type) as $name) {
                $fields[] = ['name' => $name, 'secret' => in_array($name, $secret, true), 'filled' => self::isFilled($payload[$name] ?? null)];
            }

            return new VaultItemDetailView(
                VaultViews::item($item),
                $fields,
                in_array($type, VaultItemType::documentTypes(), true) ? self::roundedSize($payload['attachmentContent'] ?? null) : null,
                $this->revealer->revealableFields($type) !== [],
                $this->guard->canAccessItem($user, $item, VaultAccessAction::Edit),
                $this->guard->canOrganiseItem($user, $item),
                $this->guard->canAccessItem($user, $item, VaultAccessAction::Delete),
                $this->guard->canAccessItem($user, $item, VaultAccessAction::Share),
            );
        });
    }

    public function reveal(VaultClientCall $call, string $ownerKey, string $itemId, string $field, string $purpose): VaultRevealedValue
    {
        // No row lock and no write unit: the audit event is sent at once and must not roll back with anything.
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId, $field, $purpose): VaultRevealedValue {
            $item = $this->visibleItem($user, $ownerKey, $itemId, false);
            self::requirePurpose($purpose);

            return $this->revealer->reveal($user, $item, $field, $purpose, $this->countRead($user, $itemId), $this->ownClientBudget());
        });
    }

    /**
     * Every field of the item that is not secret, together (2.10.0). One request for the limits and the audit.
     *
     * @throws VaultAccessDeniedException when the item is unknown, of another owner, trashed or not visible
     * @throws VaultRevealRefusedException when no field may be shown, a limit is spent or the audit failed
     * @throws VaultDecryptionFailedException
     * @throws VaultItemLimitReachedException
     * @throws VaultItemLimitUnavailableException
     *
     * @return HiddenInput<non-empty-array<string, list<string>|string>> field name => value
     *
     * @internal
     */
    public function revealDetails(VaultClientCall $call, string $ownerKey, string $itemId, string $purpose): HiddenInput
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId, $purpose): HiddenInput {
            $item = $this->visibleItem($user, $ownerKey, $itemId, false);
            self::requirePurpose($purpose);

            return $this->revealer->revealDetails($user, $item, $purpose, $this->countRead($user, $itemId), $this->ownClientBudget());
        });
    }

    private static function requirePurpose(string $purpose): void
    {
        if (!in_array($purpose, [VaultItemRevealedEvent::PURPOSE_REVEAL, VaultItemRevealedEvent::PURPOSE_COPY], true)) {
            throw new InvalidArgumentException('Unknown vault reveal purpose.');
        }
    }

    /**
     * 2.11.0: whether the item limit also counts these calls in the client budget, so the web budgets are not spent.
     */
    private function ownClientBudget(): bool
    {
        return $this->itemLimiter instanceof VaultClientItemLimiter && $this->itemLimiter->hasSecretAccessBudget();
    }

    /**
     * Counts the item in the person's limit, right before it is decrypted.
     *
     * @return Closure(): void|null
     */
    private function countRead(UserInterface $user, string $itemId): ?Closure
    {
        $limiter = $this->itemLimiter;

        return $limiter instanceof VaultClientItemLimiter
            ? static fn () => $limiter->take((string) UserIdResolver::getId($user), $itemId)
            : null;
    }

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
    ): VaultItemView {
        // The closures capture one object that hides the values: a stack trace shows what a closure captured.
        $sent = new HiddenInput(['title' => $title, 'fields' => $payload, 'tags' => $tagNames]);

        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $type, $sent, $folderId, $allowSharedFolder): VaultItemView {
            $owner                                                        = $this->targetVault($user, $ownerKey);
            ['title' => $title, 'fields' => $fields, 'tags' => $tagNames] = $sent->values();

            $input = new HiddenInput([
                'title'  => VaultClientInput::text('title', $title, VaultItemCommandsInterface::MAX_TITLE_LENGTH),
                'fields' => VaultClientInput::newFields($type, $fields),
                'tags'   => VaultClientInput::tags($tagNames),
            ]);
            $this->checkPassword($owner, $type, $input->values()['fields']);

            return $this->inUnit(function () use ($user, $owner, $type, $input, $folderId, $allowSharedFolder): VaultItemView {
                ['title' => $title, 'fields' => $fields, 'tags' => $tags] = $input->values();

                $folder = $folderId === null ? null : $this->usableFolder($user, $owner, $this->lockedFolder($folderId), $this->scopeItems);
                $this->mustNotShare($allowSharedFolder, $folder);
                // Every field of the type is stored, as the item form does.
                $payload = array_replace((new VaultItemFormData($type))->toPayload(), $fields);
                $scope   = $owner->getScope();
                $item    = $scope === null
                    ? $this->creator->create($type, $title, $user, $payload, $folder)
                    : $this->creator->createInScope($user, $type, $title, $scope, $payload, $folder);
                if ($tags !== []) {
                    $this->tags->syncItemTags($item, $user, $tags);
                }

                return VaultViews::item($item);
            });
        });
    }

    public function patch(VaultClientCall $call, string $ownerKey, string $itemId, string $editToken, VaultItemPatch $patch, bool $allowSharedFolder = false): VaultItemView
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId, $editToken, $patch, $allowSharedFolder): VaultItemView {
            [$item]   = $this->patchable($user, $ownerKey, $itemId, $patch, false);
            $newTitle = $patch->title();
            $tagNames = $patch->tagNames();
            $input    = new HiddenInput([
                'title'  => $newTitle === null ? null : VaultClientInput::text('title', $newTitle, VaultItemCommandsInterface::MAX_TITLE_LENGTH),
                'fields' => VaultClientInput::changes($item->getItemType(), $patch->fields()),
                'tags'   => $tagNames === null ? null : VaultClientInput::tags($tagNames),
            ]);
            $this->checkPassword($item->getOwner(), $item->getItemType(), $input->values()['fields']);

            return $this->inUnit(function () use ($user, $ownerKey, $itemId, $editToken, $patch, $allowSharedFolder, $input): VaultItemView {
                ['title' => $title, 'fields' => $changes, 'tags' => $tags] = $input->values();

                [$item, $folder] = $this->patchable($user, $ownerKey, $itemId, $patch, true);
                if (!hash_equals(VaultItemEditToken::of($item), $editToken)) {
                    throw new VaultItemChangedException();
                }
                $this->mustNotShare($allowSharedFolder || $folder?->getId() === $item->getFolder()?->getId(), $folder);

                $retag = $tags !== null && VaultTagService::changesTags($item, $tags);
                if ($tags !== null && $retag) {
                    $this->tags->syncItemTags($item, $user, $tags);
                }

                return VaultViews::item($this->updater->patch($item, $title ?? $item->getTitle(), $changes, $folder, $retag, $user));
            });
        });
    }

    public function moveToTrash(VaultClientCall $call, string $ownerKey, string $itemId): VaultItemView
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId): VaultItemView {
            $check = function (bool $lock) use ($user, $ownerKey, $itemId): VaultItem {
                $item = $this->visibleItem($user, $ownerKey, $itemId, $lock, allowTrashed: true);
                if ($item->isDeleted()) {
                    $this->mustRestore($user, $item);
                } else {
                    self::mustBeAllowed($this->guard->canAccessItem($user, $item, VaultAccessAction::Delete));
                }

                return $item;
            };
            $check(false);

            return $this->inUnit(function () use ($user, $check): VaultItemView {
                $item = $check(true);
                if (!$item->isDeleted()) {
                    $this->trash->moveItemToTrash($item, $user);
                }

                return VaultViews::item($item);
            });
        });
    }

    public function restore(VaultClientCall $call, string $ownerKey, string $itemId, bool $allowSharedFolder = false): VaultItemView
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId, $allowSharedFolder): VaultItemView {
            $item = $this->visibleItem($user, $ownerKey, $itemId, false, allowTrashed: true);
            $this->mustRestore($user, $item);
            $folderId = $item->getFolder()?->getId();

            return $this->inUnit(function () use ($user, $ownerKey, $itemId, $folderId, $allowSharedFolder): VaultItemView {
                // The folder first, then the item, as patch() does: nobody shares the folder between the check and the commit.
                $folder = $folderId === null ? null : $this->lockedFolder($folderId);
                $item   = $this->visibleItem($user, $ownerKey, $itemId, true, allowTrashed: true);
                $this->mustRestore($user, $item);
                if ($item->isDeleted()) {
                    if ($item->getFolder()?->getId() !== $folderId) {
                        // Another folder than the locked one: the item was moved and trashed again meanwhile.
                        throw new TransientStorageFailure();
                    }
                    $this->mustNotShare($allowSharedFolder, $folder);
                    $this->trash->restoreItem($item, $user);
                }

                return VaultViews::item($item);
            });
        });
    }

    /**
     * The item of a patch and the folder it will be in, after every right the patch needs. The target folder's row is
     * locked first, then the item's: the order of a folder trash, and before the first plain read of the unit, so its
     * grants are read as committed.
     *
     * @return array{0: VaultItem, 1: VaultFolder|null}
     */
    private function patchable(UserInterface $user, string $ownerKey, string $itemId, VaultItemPatch $patch, bool $lock): array
    {
        $folderId = $patch->folderId();
        $target   = $folderId === null ? null : VaultRowLock::find($this->entityManager, VaultFolder::class, $folderId, $lock);
        $item     = $this->visibleItem($user, $ownerKey, $itemId, $lock, folderIds: $target instanceof VaultFolder ? [$target->getId()] : []);
        $organise = $patch->hasFolder() || $patch->tagNames() !== null;
        if (!$organise || $patch->title() !== null || $patch->fields() !== []) {
            self::mustBeAllowed($this->guard->canAccessItem($user, $item, VaultAccessAction::Edit));
        }
        if ($organise) {
            self::mustBeAllowed($this->guard->canOrganiseItem($user, $item));
        }

        $current = $item->getFolder();
        if (!$patch->hasFolder() || $folderId === $current?->getId()) {
            return [$item, $current];
        }

        return [$item, $folderId === null ? null : $this->usableFolder($user, $item->getOwner(), $target, $this->scopeItems)];
    }

    /**
     * An item in a folder with active grants is shared with its people. Call it with the folder's row locked.
     *
     * @throws VaultMoveSharesItemException unless the caller allowed that
     */
    private function mustNotShare(bool $allowed, ?VaultFolder $folder): void
    {
        if ($allowed || !$folder instanceof VaultFolder) {
            return;
        }

        $now = $this->clock?->now() ?? new DateTimeImmutable();
        foreach ($this->grants->listForResource(VaultResourceType::Folder, $folder->getId()) as $grant) {
            if ($grant->isActiveAt($now)) {
                throw new VaultMoveSharesItemException();
            }
        }
    }

    /**
     * @throws VaultAccessDeniedException the answer for an unknown item: a person who may not restore learns nothing
     *                                    about the trash
     */
    private function mustRestore(UserInterface $user, VaultItem $item): void
    {
        if (!$this->guard->canAccessItem($user, $item, VaultAccessAction::Restore)) {
            throw new VaultAccessDeniedException();
        }
    }

    /**
     * The rule of the item form: a policy with `enforceOnSave` checks a typed login password; no policy, no rule. Asked
     * before any lock.
     *
     * @param array<string, list<string>|string> $fields
     */
    private function checkPassword(VaultOwner $owner, VaultItemType $type, #[SensitiveParameter] array $fields): void
    {
        $password = $type === VaultItemType::Login ? $fields['password'] ?? '' : '';
        if (!is_string($password) || $password === '') {
            return;
        }

        $policy  = $this->passwordPolicies?->forOwner($owner);
        $missing = $policy instanceof VaultPasswordPolicy && $policy->enforceOnSave ? VaultPasswordRules::missing($password, $policy) : [];
        if ($missing !== []) {
            throw new VaultInvalidFieldsException(['password' => $missing]);
        }
    }

    private static function isFilled(#[SensitiveParameter] mixed $value): bool
    {
        if (is_array($value)) {
            return array_filter($value, static fn (mixed $entry): bool => is_string($entry) && $entry !== '') !== [];
        }

        return is_scalar($value) && (string) $value !== '';
    }

    private static function roundedSize(#[SensitiveParameter] mixed $encoded): ?int
    {
        $content = is_string($encoded) ? base64_decode($encoded, true) : false;

        return $content === false || $content === '' ? null : (int) ceil(strlen($content) / VaultItemDetailView::SIZE_STEP) * VaultItemDetailView::SIZE_STEP;
    }
}
