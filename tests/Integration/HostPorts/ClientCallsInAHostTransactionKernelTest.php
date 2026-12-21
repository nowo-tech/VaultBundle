<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Integration\HostPorts;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Events;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Enum\GranteeType;
use Nowo\VaultBundle\Enum\VaultItemType;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;
use Nowo\VaultBundle\Tests\App\VariantKernel;
use PHPUnit\Framework\Attributes\Test;
use ReflectionProperty;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * 2.9.0 (audit ZOF-L1): inside a transaction of the application, the grants are read once more with a shared lock. On
 * SQLite both reads agree, so the call works; a read that sees the grants otherwise than they are stored stops it. The
 * real snapshots of MySQL and MariaDB are in {@see ConcurrentClientCallsDatabaseTest}.
 */
final class ClientCallsInAHostTransactionKernelTest extends KernelTestCase
{
    use ClientServicesSupport;

    private const PAYLOAD = ['username' => 'u', 'password' => 'REDACTED-TEST'];

    protected static function getKernelClass(): string
    {
        return VariantKernel::class;
    }

    protected function setUp(): void
    {
        $this->bootClientVariant('private_id_new_worker');
    }

    #[Test]
    public function aCallInAHostTransactionWorksAndEndsWithIt(): void
    {
        $alice = $this->ref('alice');
        $own   = $this->own('alice');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Admin);
        $host = self::hostManager($this->container)->getConnection();

        $host->beginTransaction();
        self::assertTrue($this->clientItems()->moveToTrash($this->call('bob'), $own, $item->id)->isTrashed());
        $host->rollBack();

        self::assertFalse($this->query()->findById($item->id)?->isTrashed());
    }

    #[Test]
    public function grantsReadOtherwiseThanStoredStopTheCall(): void
    {
        $alice = $this->ref('alice');
        $own   = $this->own('alice');
        $item  = $this->items()->create($alice, VaultItemType::Login, 'T', self::PAYLOAD);
        $grant = $this->grants()->grant($alice, VaultResourceType::Item, $item->id, GranteeType::User, $this->id('bob'), VaultPermission::Admin);
        $host  = self::hostManager($this->container)->getConnection();

        // Inside the call's own unit, the entity read of the grants answers from an older snapshot.
        $snapshot = new class($grant->id, $host) {
            public function __construct(private readonly string $grantId, private readonly Connection $connection)
            {
            }

            public function postLoad(PostLoadEventArgs $args): void
            {
                $grant = $args->getObject();
                if ($grant instanceof VaultGrant && $grant->getId() === $this->grantId && $this->connection->getTransactionNestingLevel() > 1) {
                    (new ReflectionProperty(VaultGrant::class, 'permission'))->setValue($grant, VaultPermission::Read);
                }
            }
        };
        $events = self::hostManager($this->container)->getEventManager();
        $events->addEventListener([Events::postLoad], $snapshot);

        $host->beginTransaction();
        try {
            $this->assertThrows(TransientStorageFailure::class, fn (): mixed => $this->clientItems()->moveToTrash($this->call('bob'), $own, $item->id));
        } finally {
            $events->removeEventListener([Events::postLoad], $snapshot);
            $host->rollBack();
        }

        self::assertFalse($this->query()->findById($item->id)?->isTrashed());
        self::assertTrue($this->clientItems()->moveToTrash($this->call('bob'), $own, $item->id)->isTrashed());
    }
}
