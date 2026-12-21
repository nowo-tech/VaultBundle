<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\VaultBundle\Dto\VaultItemPatch;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Event\VaultGrantPolicyCheckEvent;
use Nowo\VaultBundle\Exception\VaultAccessDeniedException;
use Nowo\VaultBundle\Exception\VaultGrantRefusedException;
use Nowo\VaultBundle\Repository\VaultFolderRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultGrantRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultItemRepositoryInterface;
use Nowo\VaultBundle\Repository\VaultTagRepositoryInterface;
use Nowo\VaultBundle\Service\VaultGrantService;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

use function assert;
use function str_repeat;
use function strtoupper;

/**
 * 2.9.0: ids that a database would change, refuse or fold. What the rules compared is what is stored, and an id nobody
 * has is unknown, whatever its bytes.
 */
#[Group('database')]
final class ClientInputIdsKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST'];

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function variants(): iterable
    {
        yield 'relation mapping' => ['private_relation_new_worker'];
        yield 'id mapping' => ['private_id_new_worker'];
    }

    #[Test]
    #[DataProvider('variants')]
    public function aGranteeIdTheDatabaseWouldChangeIsRefusedBeforeThePolicyIsAsked(string $variant): void
    {
        $this->bootClientVariant($variant);
        $alice   = $this->ref('alice');
        $own     = $this->own('alice');
        $item    = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $folder  = $this->folders()->create($alice, 'F');
        $service = $this->container->get(VaultGrantService::class);
        assert($service instanceof VaultGrantService);
        // A host rule that refuses one person by id.
        $bob = $this->id('bob');
        $this->dispatcher()->addListener(VaultEvents::GRANT_POLICY_CHECK, static function (VaultGrantPolicyCheckEvent $event) use ($bob): void {
            if ($event->getGranteeId() === $bob) {
                $event->deny('no_bob');
            }
        });

        $bad = ['', "\0", $bob . "\0z", $this->id('alice') . "\0", $bob . "\n", "a\tb", "a\u{85}b", "\x7f", "\xff", $bob . "\xc3", str_repeat('x', 129), str_repeat('é', 129)];
        foreach ($bad as $index => $grantee) {
            foreach ([GranteeType::User, GranteeType::Team] as $type) {
                foreach ([
                    'client'   => fn (): mixed => $this->clientGrants()->grantItem($this->call('alice'), $own, $item->id, $type, $grantee, VaultPermission::Read),
                    'commands' => fn (): mixed => $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, $type, $grantee, VaultPermission::Read),
                    'service'  => fn (): mixed => $service->grantAs($this->users['alice'], VaultResourceType::Item, $item->id, $type, $grantee, VaultPermission::Read),
                ] as $via => $grant) {
                    try {
                        $grant();
                        self::fail('Grantee ' . $index . ' was accepted by the ' . $via . '.');
                    } catch (VaultGrantRefusedException $exception) {
                        self::assertSame(VaultGrantRefusedException::GRANTEE_NOT_ALLOWED, $exception->getReason(), $via . ' ' . $index);
                    }
                }
            }
        }
        self::assertSame([], $this->eventsNamed(VaultEvents::GRANT_POLICY_CHECK), 'refused before the policy is asked');
        self::assertSame(0, (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_grants'));
        $this->assertThrows(VaultAccessDeniedException::class, fn (): mixed => $this->clientItems()->reveal($this->call('bob'), $own, $item->id, 'password', 'reveal'));

        // The rule itself works, and the longest id and a space inside one are fine.
        try {
            $this->clientGrants()->grantItem($this->call('alice'), $own, $item->id, GranteeType::User, $bob, VaultPermission::Read);
            self::fail('The host refuses bob.');
        } catch (VaultGrantRefusedException $exception) {
            self::assertSame('no_bob', $exception->getReason());
        }
        foreach ([str_repeat('é', 128), 'team 9'] as $grantee) {
            self::assertSame($grantee, $this->clientGrants()->grantItem($this->call('alice'), $own, $item->id, GranteeType::Team, $grantee, VaultPermission::Read)->granteeId);
        }
    }

    #[Test]
    #[DataProvider('variants')]
    public function anIdThatIsNotUtf8IsUnknown(string $variant): void
    {
        $this->bootClientVariant($variant);
        $call = $this->call('alice');
        $own  = $this->own('alice');
        $item = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD);
        $none = VaultItemPatch::none();

        foreach (["\xff", $item->id . "\xff", $item->id . "\0"] as $index => $id) {
            foreach ([
                'view'           => fn (): mixed => $this->clientItems()->view($call, $own, $id),
                'reveal'         => fn (): mixed => $this->clientItems()->reveal($call, $own, $id, 'password', 'reveal'),
                'create'         => fn (): mixed => $this->clientItems()->create($call, $own, VaultItemType::Login, 'N', self::PAYLOAD, $id),
                'patch'          => fn (): mixed => $this->clientItems()->patch($call, $own, $id, $item->editToken, $none->withTitle('N')),
                'patch, folder'  => fn (): mixed => $this->clientItems()->patch($call, $own, $item->id, $item->editToken, $none->withFolder($id)),
                'trash'          => fn (): mixed => $this->clientItems()->moveToTrash($call, $own, $id),
                'restore'        => fn (): mixed => $this->clientItems()->restore($call, $own, $id),
                'folder create'  => fn (): mixed => $this->clientFolders()->create($call, $own, 'N', $id),
                'folder rename'  => fn (): mixed => $this->clientFolders()->rename($call, $own, $id, 'N'),
                'folder trash'   => fn (): mixed => $this->clientFolders()->moveToTrash($call, $own, $id),
                'folder restore' => fn (): mixed => $this->clientFolders()->restore($call, $own, $id),
                'grant list'     => fn (): mixed => $this->clientGrants()->listForItem($call, $own, $id),
                'grant'          => fn (): mixed => $this->clientGrants()->grantItem($call, $own, $id, GranteeType::User, $this->id('bob'), VaultPermission::Read),
                'revoke'         => fn (): mixed => $this->clientGrants()->revoke($call, $own, $id),
            ] as $method => $run) {
                $this->assertThrows(VaultAccessDeniedException::class, $run, $method . ' ' . $index);
            }
        }
    }

    /**
     * 2.10.0 (audit ZOF-v-I4): the repositories themselves. PostgreSQL refuses such an id with an error, and a failed
     * statement ends the transaction it runs in.
     */
    #[Test]
    #[DataProvider('variants')]
    public function theRepositoriesKnowNoIdThatIsNotUtf8(string $variant): void
    {
        $this->bootClientVariant($variant);
        $item       = $this->items()->create($this->ref('alice'), VaultItemType::Login, 'T', self::PAYLOAD, null, ['work']);
        $connection = self::hostManager($this->container)->getConnection();
        $connection->beginTransaction();
        foreach ([VaultItemRepositoryInterface::class, VaultFolderRepositoryInterface::class, VaultTagRepositoryInterface::class, VaultGrantRepositoryInterface::class] as $port) {
            $rows = $this->container->get($port);
            assert($rows instanceof VaultItemRepositoryInterface || $rows instanceof VaultFolderRepositoryInterface || $rows instanceof VaultTagRepositoryInterface || $rows instanceof VaultGrantRepositoryInterface);
            foreach (["\xff", $item->id . "\xff", "\xc3", $item->id . "\0", ''] as $id) {
                self::assertNull($rows->findById($id), $port);
            }
        }
        $rows = $this->container->get(VaultItemRepositoryInterface::class);
        assert($rows instanceof VaultItemRepositoryInterface);
        self::assertSame($item->id, $rows->findById($item->id)?->getId(), 'the transaction still works');
        $connection->commit();
    }

    #[Test]
    #[DataProvider('variants')]
    public function aLookAlikeOwnerKeyIsAnotherOwner(string $variant): void
    {
        $this->bootClientVariant($variant);
        $call   = $this->call('alice');
        $own    = $this->own('alice');
        $alice  = $this->ref('alice');
        $id     = $this->id('alice');
        $mine   = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $scoped = $this->items()->createInScope($alice, 'org-1', VaultItemType::Login, 'S', self::PAYLOAD);
        $folder = $this->folders()->create($alice, 'F');

        $keys = [
            $mine->id   => [strtoupper($own), 'User:' . $id, ' ' . $own, $own . ' ', $own . "\0", $own . "\n", "user:\u{a0}" . $id, 'user: ' . $id, 'user:0' . $id, 'user:', '', 'null', $id],
            $scoped->id => ['scope:ORG-1', 'SCOPE:org-1', ' scope:org-1', 'scope:org-1 ', "scope:org-1\0", "scope:org-1\n", "scope:org\u{2010}1", 'scope:', 'org-1'],
        ];
        foreach ($keys as $itemId => $lookAlikes) {
            foreach ($lookAlikes as $index => $key) {
                foreach ([
                    'view'          => fn (): mixed => $this->clientItems()->view($call, $key, $itemId),
                    'reveal'        => fn (): mixed => $this->clientItems()->reveal($call, $key, $itemId, 'password', 'reveal'),
                    'trash'         => fn (): mixed => $this->clientItems()->moveToTrash($call, $key, $itemId),
                    'grant list'    => fn (): mixed => $this->clientGrants()->listForItem($call, $key, $itemId),
                    'create'        => fn (): mixed => $this->clientItems()->create($call, $key, VaultItemType::Login, 'N', self::PAYLOAD),
                    'folder rename' => fn (): mixed => $this->clientFolders()->rename($call, $key, $folder->id, 'N'),
                    'folder create' => fn (): mixed => $this->clientFolders()->create($call, $key, 'N'),
                ] as $method => $run) {
                    $this->assertThrows(VaultAccessDeniedException::class, $run, $method . ' ' . $index);
                }
            }
        }
        self::assertSame($mine->id, $this->clientItems()->view($call, $own, $mine->id)->item->id);
        self::assertSame($scoped->id, $this->clientItems()->view($call, 'scope:org-1', $scoped->id)->item->id);
    }
}
