<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Service;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Nowo\VaultBundle\Doctrine\VaultWriteUnit;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultAccessAction;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Nowo\VaultBundle\Internal\VaultClientServiceTrait;
use Nowo\VaultBundle\Internal\VaultViews;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use Nowo\VaultBundle\Support\VaultUserRefResolver;
use Nowo\VaultBundle\ValueObject\VaultClientCall;
use Nowo\VaultBundle\View\VaultGrantView;
use Symfony\Component\Security\Core\User\UserInterface;

use function array_map;

/**
 * The vault's {@see VaultClientGrantsInterface} (2.9.0) over {@see VaultGrantCommands} and {@see VaultGrantService}.
 * Stateless (FrankenPHP worker mode, kernel reset off).
 */
final readonly class VaultClientGrants implements VaultClientGrantsInterface
{
    use VaultClientServiceTrait;

    /**
     * @param EntityManagerInterface $entityManager the vault's private manager (exact-id lookups)
     */
    public function __construct(
        private VaultGrantCommands $commands,
        private VaultGrantService $grants,
        private VaultAccessGuard $guard,
        private VaultUserRefResolver $refs,
        private VaultUserReferenceResolverInterface $references,
        private EntityManagerInterface $entityManager,
        private VaultClientOriginStack $origins,
        private ?VaultWriteUnit $writeUnit = null,
    ) {
    }

    public function listForItem(VaultClientCall $call, string $ownerKey, string $itemId): array
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $itemId): array {
            $this->mustShare($user, $ownerKey, $itemId, false);

            return array_map(static fn (VaultGrant $grant): VaultGrantView => VaultViews::grant($grant), $this->grants->listForResource(VaultResourceType::Item, $itemId));
        });
    }

    public function grantItem(
        VaultClientCall $call,
        string $ownerKey,
        string $itemId,
        GranteeType $granteeType,
        string $granteeId,
        VaultPermission $permission,
        ?DateTimeImmutable $expiresAt = null,
    ): VaultGrantView {
        return $this->forClient($call, function (UserInterface $user) use ($call, $ownerKey, $itemId, $granteeType, $granteeId, $permission, $expiresAt): VaultGrantView {
            $this->mustShare($user, $ownerKey, $itemId, false);

            return $this->inUnit(function () use ($user, $call, $ownerKey, $itemId, $granteeType, $granteeId, $permission, $expiresAt): VaultGrantView {
                $this->mustShare($user, $ownerKey, $itemId, true);

                return $this->commands->grant($call->actor, VaultResourceType::Item, $itemId, $granteeType, $granteeId, $permission, $expiresAt);
            });
        });
    }

    public function revoke(VaultClientCall $call, string $ownerKey, string $grantId): bool
    {
        return $this->forClient($call, function (UserInterface $user) use ($ownerKey, $grantId): bool {
            $grant = $grantId === '' ? null : $this->grants->findById($grantId);
            if (!$grant instanceof VaultGrant || $grant->getId() !== $grantId || $grant->getResourceType() !== VaultResourceType::Item) {
                throw new VaultAccessDeniedException();
            }
            $itemId = $grant->getResourceId();
            $this->mustShare($user, $ownerKey, $itemId, false);

            return $this->inUnit(function () use ($user, $ownerKey, $itemId, $grant): bool {
                $this->mustShare($user, $ownerKey, $itemId, true);

                return $this->grants->revokeAs($user, $grant);
            });
        });
    }

    private function mustShare(UserInterface $user, string $ownerKey, string $itemId, bool $lock): void
    {
        $item = $this->visibleItem($user, $ownerKey, $itemId, $lock);
        self::mustBeAllowed($this->guard->canAccessItem($user, $item, VaultAccessAction::Share));
    }
}
