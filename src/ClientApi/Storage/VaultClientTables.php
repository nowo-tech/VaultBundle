<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi\Storage;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Name\Identifier;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Nowo\VaultBundle\Doctrine\VaultExtensionTokenTable;

use function array_map;
use function class_exists;
use function gmdate;
use function hash;

use const DATE_ATOM;

/**
 * The two tables of the client API's exact limits (2.10.0), which exist only when the API is on:
 *
 * - `<prefix>_client_limit_locks`: one row per person, locked while a request is counted;
 * - `<prefix>_client_item_uses`: one row per person, kind and item, with the time of the last use; since 2.11.0 also one row
 *   per request of the client budget (kind {@see self::KIND_SECRET_ACCESS}, a random key, the time), when that budget is on.
 *
 * A person is a SHA-256 of the user id, so a database collation can never mix two people. Both tables hold no value, no
 * title and no token. The schema tool and the migrations see them through {@see postGenerateSchema()}. Stateless.
 *
 * @internal
 */
final readonly class VaultClientTables
{
    /** Rows older than this are of no use to any limit. */
    public const KEEP_SECONDS = 86400;

    /** 2.11.0: the kind of the rows of the client budget of requests that open values (`client_api.secret_access_rate_limit`). */
    public const KIND_SECRET_ACCESS = 'secret_access';

    public string $locks;

    public string $uses;

    /**
     * @param string $prefix the vault's table prefix, without the underscore
     * @param bool $enabled whether the client API is on: only then the tables belong to the schema
     */
    public function __construct(
        private string $prefix = 'vault',
        private bool $enabled = true,
    ) {
        $this->locks = $prefix . '_client_limit_locks';
        $this->uses  = $prefix . '_client_item_uses';
    }

    public static function personKey(string $userId): string
    {
        return hash('sha256', $userId);
    }

    /**
     * Adds the tables to the schema of the vault's entity manager (Doctrine event `postGenerateSchema`).
     */
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        // Only the schema that has the vault's own tables gets them (an application may have several managers).
        $schema = $args->getSchema();
        if (!$this->enabled || !$schema->hasTable($this->prefix . '_items') || $schema->hasTable($this->uses)) {
            return;
        }

        $locks = $schema->createTable($this->locks);
        $locks->addColumn('person_key', Types::STRING, ['length' => 64]);
        $locks->addColumn('version', Types::BIGINT, ['default' => 0]);
        self::primaryKey($locks, ['person_key']);

        $uses = $schema->createTable($this->uses);
        $uses->addColumn('person_key', Types::STRING, ['length' => 64]);
        $uses->addColumn('kind', Types::STRING, ['length' => 16]);
        $uses->addColumn('item_id', Types::STRING, ['length' => 36]);
        $uses->addColumn('used_at', Types::BIGINT);
        self::primaryKey($uses, ['person_key', 'kind', 'item_id']);
        $uses->addIndex(['used_at'], $this->uses . '_used_at_idx');
    }

    /**
     * What the API stored about a person, for the personal-data export.
     *
     * @return list<array{item_id: string, kind: string, used_at: string}>
     */
    public function rowsOf(Connection $connection, string $userId): array
    {
        if (!$this->exist($connection)) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            // 2.11.0: a row of the client budget has a random key and no item.
            'item_id' => (string) $row['kind'] === self::KIND_SECRET_ACCESS ? '' : (string) $row['item_id'],
            'kind'    => (string) $row['kind'],
            'used_at' => gmdate(DATE_ATOM, (int) $row['used_at']),
        ], $connection->fetchAllAssociative('SELECT item_id, kind, used_at FROM ' . $this->uses . ' WHERE person_key = ? ORDER BY used_at, item_id', [self::personKey($userId)]));
    }

    /**
     * Deletes everything stored about a person; returns the number of uses. It joins an open transaction.
     *
     * The lock row goes first: a request that is counting holds it, so this waits and then sees what that request saved.
     * The other way round the new use would stay, and the two could deadlock.
     */
    public function erase(Connection $connection, string $userId): int
    {
        if (!$this->exist($connection)) {
            return 0;
        }

        $person = self::personKey($userId);
        $connection->executeStatement('DELETE FROM ' . $this->locks . ' WHERE person_key = ?', [$person]);

        return (int) $connection->executeStatement('DELETE FROM ' . $this->uses . ' WHERE person_key = ?', [$person]);
    }

    /**
     * Deletes the uses that no limit counts any more; returns how many.
     */
    public function purge(Connection $connection, int $now): int
    {
        return (int) $connection->executeStatement('DELETE FROM ' . $this->uses . ' WHERE used_at <= ?', [$now - self::KEEP_SECONDS]);
    }

    /**
     * The tables may be missing (the API was never on) or left from the time it was on.
     */
    private function exist(Connection $connection): bool
    {
        return (new VaultExtensionTokenTable($this->uses))->tableExists($connection) && (new VaultExtensionTokenTable($this->locks))->tableExists($connection);
    }

    /**
     * @param non-empty-list<non-empty-string> $columns
     */
    private static function primaryKey(Table $table, array $columns): void
    {
        if (class_exists(PrimaryKeyConstraint::class)) {
            $table->addPrimaryKeyConstraint(new PrimaryKeyConstraint(null, array_map(static fn (string $column): UnqualifiedName => new UnqualifiedName(Identifier::unquoted($column)), $columns), true));

            return;
        }

        // doctrine/dbal before 4.3
        $table->setPrimaryKey($columns); // @codeCoverageIgnore
    }
}
