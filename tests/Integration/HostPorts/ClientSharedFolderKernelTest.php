<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Exception\VaultMoveSharesItemException;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * 2.9.0: an item that a client call puts in a shared folder is shared at once. create() and restore() ask for the same
 * consent as patch().
 */
#[Group('database')]
final class ClientSharedFolderKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST'];

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    protected function setUp(): void
    {
        $this->bootClientVariant('private_relation_new_worker');
    }

    #[Test]
    public function createIntoASharedFolderMustBeAllowed(): void
    {
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $call   = $this->call('alice');
        $folder = $this->folders()->create($alice, 'F');
        self::assertSame($folder->id, $this->clientItems()->create($call, $own, VaultItemType::Login, 'Before', self::PAYLOAD, $folder->id)->folderId);

        $grant        = $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $this->events = [];
        $this->assertThrows(VaultMoveSharesItemException::class, fn (): mixed => $this->clientItems()->create($call, $own, VaultItemType::Login, 'Refused', self::PAYLOAD, $folder->id));
        self::assertSame(0, $this->changeCount());
        self::assertSame(1, (int) self::hostManager($this->container)->getConnection()->fetchOne('SELECT COUNT(*) FROM vault_items'));

        $item = $this->clientItems()->create($call, $own, VaultItemType::Login, 'Allowed', self::PAYLOAD, $folder->id, allowSharedFolder: true);
        self::assertSame('Allowed', $this->clientItems()->view($this->call('bob'), $own, $item->id)->item->title);

        // An expired grant shares nothing.
        $this->sql('UPDATE vault_grants SET expires_at = ? WHERE id = ?', ['2020-01-01 00:00:00', $grant->id]);
        self::assertSame($folder->id, $this->clientItems()->create($call, $own, VaultItemType::Login, 'After', self::PAYLOAD, $folder->id)->folderId);
    }

    #[Test]
    public function restoreIntoAFolderSharedMeanwhileMustBeAllowed(): void
    {
        $alice  = $this->ref('alice');
        $own    = $this->own('alice');
        $call   = $this->call('alice');
        $folder = $this->folders()->create($alice, 'F');
        $item   = $this->clientItems()->create($call, $own, VaultItemType::Login, 'T', self::PAYLOAD, $folder->id);
        $this->clientItems()->moveToTrash($call, $own, $item->id);
        self::assertFalse($this->clientItems()->restore($call, $own, $item->id)->isTrashed());

        $this->clientItems()->moveToTrash($call, $own, $item->id);
        $this->grants()->grant($alice, VaultResourceType::Folder, $folder->id, GranteeType::User, $this->id('bob'), VaultPermission::Read);
        $this->events = [];
        $this->assertThrows(VaultMoveSharesItemException::class, fn (): mixed => $this->clientItems()->restore($call, $own, $item->id));
        self::assertSame(0, $this->changeCount());
        self::assertTrue($this->stored($item->id)->isDeleted());

        self::assertFalse($this->clientItems()->restore($call, $own, $item->id, true)->isTrashed());
        self::assertSame('T', $this->clientItems()->view($this->call('bob'), $own, $item->id)->item->title);
        // Active already: nothing changes, so nothing is asked.
        self::assertFalse($this->clientItems()->restore($call, $own, $item->id)->isTrashed());
        self::assertCount(1, $this->eventsNamed(VaultEvents::ITEM_CHANGED));
    }

    #[Test]
    public function anItemThatChangedItsFolderMeanwhileIsRestoredByTheNextCall(): void
    {
        $alice = $this->ref('alice');
        $own   = $this->own('alice');
        $call  = $this->call('alice');
        $first = $this->folders()->create($alice, 'First');
        $other = $this->folders()->create($alice, 'Other');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD, $first->id);
        $this->items()->moveToTrash($alice, $item->id);
        $moved = false;
        $this->dispatcher()->addListener(VaultEvents::ITEM_ACCESS_CHECK, function () use ($item, $other, &$moved): void {
            if (!$moved) {
                // Between the first check and the locks: the vault has read the old folder.
                $moved = true;
                self::hostManager($this->container)->getConnection()->executeStatement('UPDATE vault_items SET folder_id = ? WHERE id = ?', [$other->id, $item->id]);
            }
        });

        $this->assertThrows(TransientStorageFailure::class, fn (): mixed => $this->clientItems()->restore($call, $own, $item->id));
        self::assertTrue($this->stored($item->id)->isDeleted());
        $restored = $this->clientItems()->restore($call, $own, $item->id);
        self::assertSame([$other->id, false], [$restored->folderId, $restored->isTrashed()]);
    }
}
