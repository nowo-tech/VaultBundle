<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use DateTimeImmutable;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Exception\VaultGrantRefusedException;
use Nowo\VaultBundle\Repository\VaultGrantExpiryRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultGrantRepositoryInterface;
use Nowo\VaultBundle\Service\VaultGrantResult;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use Nowo\VaultBundle\View\VaultGrantView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function assert;
use function strtoupper;

/**
 * 2.9.0: the same grant twice. MySQL and MariaDB count an UPDATE that changes nothing as 0 rows, which the vault read as
 * "the grant is gone" and answered with a second INSERT (unique constraint error).
 */
#[Group('database')]
final class RepeatedGrantKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    /**
     * 2.10.0 (audit ZOK-I6): MySQL and MariaDB find the item by an id in capitals. The grant would be stored with that
     * spelling, give no access, and the host's policy would have been asked about it.
     */
    #[Test]
    public function theServiceTakesTheExactIdOnly(): void
    {
        $this->bootClientVariant('private_relation_new_worker');
        $item    = $this->items()->create($this->ref('alice'), VaultItemType::SecureNote, 'N', ['content' => 'x']);
        $folder  = $this->folders()->create($this->ref('alice'), 'F');
        $service = $this->container->get(VaultGrantService::class);
        assert($service instanceof VaultGrantService);
        $this->events = [];
        foreach ([[VaultResourceType::Item, $item->id], [VaultResourceType::Folder, $folder->id]] as [$type, $id]) {
            try {
                $service->grantAs($this->users['alice'], $type, strtoupper($id), GranteeType::Team, 'team-9', VaultPermission::Read);
                self::fail('It was granted.');
            } catch (VaultGrantRefusedException $refused) {
                self::assertSame(VaultGrantRefusedException::ACTOR_CANNOT_SHARE, $refused->getReason());
            }
        }
        self::assertSame([], $this->eventsNamed(VaultEvents::GRANT_POLICY_CHECK));
        self::assertSame(0, (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_grants'));
    }

    /**
     * @return iterable<string, array{0: string, 1: string|null}>
     */
    public static function calls(): iterable
    {
        foreach (['commands', 'client', 'service'] as $via) {
            yield $via . ', permanent' => [$via, null];
            yield $via . ', temporary' => [$via, '+2 days'];
        }
    }

    #[Test]
    #[DataProvider('calls')]
    public function theSameGrantAgainChangesNothingAndSendsNoEvent(string $via, ?string $expiry): void
    {
        $this->bootClientVariant('private_relation_new_worker');
        $expiresAt = $expiry === null ? null : new DateTimeImmutable($expiry);
        $item      = $this->items()->create($this->ref('alice'), VaultItemType::SecureNote, 'N', ['content' => 'x']);
        $service   = $this->container->get(VaultGrantService::class);
        assert($service instanceof VaultGrantService);
        $grant = fn (VaultPermission $permission): ?VaultGrantResult => match ($via) {
            'commands' => $this->grants()->grant($this->ref('alice'), VaultResourceType::Item, $item->id, GranteeType::Team, 'team-9', $permission, $expiresAt)->result,
            'client'   => $this->clientGrants()->grantItem($this->call('alice'), $this->own('alice'), $item->id, GranteeType::Team, 'team-9', $permission, $expiresAt)->result,
            default    => $service->grantAs($this->users['alice'], VaultResourceType::Item, $item->id, GranteeType::Team, 'team-9', $permission, $expiresAt),
        };

        $this->events = [];
        self::assertSame(VaultGrantResult::Created, $grant(VaultPermission::Read));
        $id = $this->listed($item->id)[0]->id;
        self::assertSame(VaultGrantResult::Unchanged, $grant(VaultPermission::Read));
        self::assertSame(VaultGrantResult::Unchanged, $grant(VaultPermission::Read), 'as often as the client repeats it');
        self::assertCount(1, $this->eventsNamed(VaultEvents::GRANT_CREATED));
        self::assertSame(1, $this->changeCount(), 'no event for a repeated grant');
        self::assertCount(3, $this->eventsNamed(VaultEvents::GRANT_POLICY_CHECK), 'the host still decides on every call');

        $listed = $this->listed($item->id);
        self::assertCount(1, $listed);
        self::assertSame([$id, VaultPermission::Read], [$listed[0]->id, $listed[0]->permission]);
        self::assertSame($expiresAt?->format('Y-m-d H:i:s'), $listed[0]->expiresAt?->format('Y-m-d H:i:s'));

        if ($expiry === null) {
            self::assertSame(VaultGrantResult::Updated, $grant(VaultPermission::Write), 'another permission is still a change');
            self::assertCount(1, $this->eventsNamed(VaultEvents::GRANT_UPDATED));
        }
    }

    #[Test]
    public function theRepositoryTellsAnUnchangedGrantFromAGoneOne(): void
    {
        $this->bootClientVariant('private_relation_new_worker');
        $alice  = $this->ref('alice');
        $item   = $this->items()->create($alice, VaultItemType::SecureNote, 'N', ['content' => 'x']);
        $folder = $this->folders()->create($alice, 'F');
        $rows   = $this->container->get(VaultGrantRepositoryInterface::class);
        assert($rows instanceof VaultGrantExpiryRepositoryInterface);
        $connection = self::hostManager($this->container)->getConnection();
        foreach ([[VaultResourceType::Item, $item->id], [VaultResourceType::Folder, $folder->id]] as [$type, $resourceId]) {
            $grant = $this->grants()->grant($alice, $type, $resourceId, GranteeType::Team, 'team-9', VaultPermission::Read);
            self::assertTrue($rows->updatePermissionAndExpiry($grant->id, VaultPermission::Read, null));
            $connection->beginTransaction();
            self::assertTrue($rows->updatePermissionAndExpiry($grant->id, VaultPermission::Read, null), 'inside a transaction of the host');
            $connection->commit();

            $this->sql('DELETE FROM vault_grants WHERE id = ?', [$grant->id]);
            self::assertFalse($rows->updatePermissionAndExpiry($grant->id, VaultPermission::Read, null));
            self::assertSame(VaultGrantResult::Created, $this->grants()->grant($alice, $type, $resourceId, GranteeType::Team, 'team-9', VaultPermission::Read)->result, 'a grant that disappeared is created again');
        }
    }

    /**
     * @return list<VaultGrantView>
     */
    private function listed(string $itemId): array
    {
        return $this->clientGrants()->listForItem($this->call('alice'), $this->own('alice'), $itemId);
    }
}
