<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Tests\Unit\ClientApi;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Platforms\MySQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\ClientApi\VaultClientItemLimiter;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function str_starts_with;

final class VaultClientLimitStorageTest extends TestCase
{
    #[Test]
    public function onlyTheSchemaOfTheVaultGetsTheTablesAndOnlyOnce(): void
    {
        $args   = fn (Schema $schema): GenerateSchemaEventArgs => new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema);
        $tables = new VaultClientTables('safe');

        $foreign = new Schema();
        $tables->postGenerateSchema($args($foreign));
        self::assertCount(0, $foreign->getTables());

        $vault = new Schema();
        $vault->createTable('safe_items');
        (new VaultClientTables('safe', false))->postGenerateSchema($args($vault));
        self::assertCount(1, $vault->getTables());
        $tables->postGenerateSchema($args($vault));
        $tables->postGenerateSchema($args($vault));
        self::assertTrue($vault->hasTable('safe_client_limit_locks') && $vault->hasTable('safe_client_item_uses'));
        self::assertCount(3, $vault->getTables());
    }

    #[Test]
    public function rowsLeftFromBeforeAreFoundWhenTheApiIsOff(): void
    {
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $off        = new VaultClientTables('vault', false);
        self::assertSame([[], 0], [$off->rowsOf($connection, '1'), $off->erase($connection, '1')]);

        $schema = new Schema();
        $schema->createTable('vault_items')->addColumn('id', 'integer');
        (new VaultClientTables())->postGenerateSchema(new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema));
        foreach ($schema->toSql(new SQLitePlatform()) as $sql) {
            $connection->executeStatement($sql);
        }
        $connection->insert('vault_client_item_uses', ['person_key' => VaultClientTables::personKey('1'), 'kind' => 'read', 'item_id' => 'i', 'used_at' => 0]);
        self::assertSame([['item_id' => 'i', 'kind' => 'read', 'used_at' => '1970-01-01T00:00:00+00:00']], $off->rowsOf($connection, '1'));
        self::assertSame(1, $off->erase($connection, '1'));
        self::assertSame([], $off->rowsOf($connection, '1'));
    }

    #[Test]
    public function aLostRollbackClosesTheConnectionAndRefuses(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('getDatabasePlatform')->willReturn(new MySQLPlatform());
        $connection->method('isTransactionActive')->willReturnOnConsecutiveCalls(false, true);
        // The lock row is there after INSERT IGNORE, but the first statement of the transaction does not find it.
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql): int {
            self::assertTrue(str_starts_with($sql, 'INSERT IGNORE') || str_starts_with($sql, 'UPDATE'));

            return 0;
        });
        $connection->method('rollBack')->willThrowException(new RuntimeException('gone'));
        $connection->expects(self::never())->method('commit');
        $connection->expects(self::once())->method('close');

        $this->expectException(VaultItemLimitUnavailableException::class);
        $this->limiter($connection)->take('1', 'i');
    }

    #[Test]
    public function nobodyIsNotCounted(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects(self::never())->method('executeStatement');
        $this->expectException(VaultItemLimitUnavailableException::class);
        $this->limiter($connection)->take('', 'i');
    }

    private function limiter(Connection $connection): VaultClientItemLimiter
    {
        $manager = $this->createStub(EntityManagerInterface::class);
        $manager->method('getConnection')->willReturn($connection);

        return new VaultClientItemLimiter($manager, new VaultClientTables(), ['read' => ['hour' => 20, 'day' => 60]]);
    }
}
