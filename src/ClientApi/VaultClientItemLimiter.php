<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\ClientApi;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Nowo\VaultBundle\ClientApi\Storage\VaultClientTables;
use Nowo\VaultBundle\Event\VaultClientLimitReachedEvent;
use Nowo\VaultBundle\Event\VaultEvents;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_values;
use function count;
use function max;
use function sort;

/**
 * The exact limit on different items a person opens through API clients (2.10.0), over all devices and sessions.
 *
 * It counts in its own short transaction on the vault's connection, committed before anything is decrypted, so work that
 * fails afterwards still counts:
 *
 * 1. the person's lock row is created in a statement of its own, committed first, so two first requests cannot fail each
 *    other;
 * 2. the first statement of the transaction locks that row. Rows are read only after it: a request that waited never counts
 *    from an old snapshot (MySQL and MariaDB);
 * 3. the lock is gone before the host application, the decryption or the audit is called.
 *
 * Every failure refuses, also a transaction that is already open: its rollback would undo the count. Not in the cache:
 * clearing it would start a new count. Stateless.
 *
 * @internal
 */
final readonly class VaultClientItemLimiter
{
    public const KIND_READ = 'read';

    private const WINDOWS = ['hour' => 3600, 'day' => VaultClientTables::KEEP_SECONDS];

    /**
     * @param array<string, array{hour: int, day: int}> $limits kind => different items per window
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private VaultClientTables $tables,
        private array $limits,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?VaultClientOriginStack $origins = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * Counts the item for the person, once per window however often it is opened.
     *
     * @throws VaultItemLimitReachedException when the item would be one too many; nothing was counted
     * @throws VaultItemLimitUnavailableException when it could not be counted
     */
    public function take(string $userId, string $itemId, string $kind = self::KIND_READ): void
    {
        try {
            $refusal = $this->count($userId, $itemId, $kind);
        } catch (Throwable $exception) {
            $this->logger?->error('Vault item limit refused: it could not be counted.', ['bundle' => 'nowo_vault', 'action' => 'client_item_limit_failed', 'user_id' => $userId, 'exception' => $exception::class]);

            throw new VaultItemLimitUnavailableException();
        }
        if ($refusal === null) {
            return;
        }

        [$window, $retryAfter] = $refusal;
        $this->logger?->warning('Vault item limit reached.', ['bundle' => 'nowo_vault', 'action' => 'client_item_limit', 'user_id' => $userId, 'kind' => $kind, 'window' => $window]);
        try {
            $this->eventDispatcher?->dispatch(
                new VaultClientLimitReachedEvent($userId, $kind, $window, $this->limits[$kind][$window], $retryAfter, $this->origins?->current()),
                VaultEvents::CLIENT_LIMIT_REACHED,
            );
        } catch (Throwable $exception) {
            // The refusal stands, whatever the listener does.
            $this->logger?->error('A listener of a reached vault item limit failed.', ['bundle' => 'nowo_vault', 'action' => 'client_item_limit', 'exception' => $exception::class]);
        }

        throw new VaultItemLimitReachedException($kind, $window, $retryAfter);
    }

    /**
     * @return array{0: string, 1: int}|null the full window and the seconds to wait, or null when the item was counted
     */
    private function count(string $userId, string $itemId, string $kind): ?array
    {
        $connection = $this->entityManager->getConnection();
        if ($userId === '') {
            throw new LogicException('Nobody to count for.');
        }
        if ($connection->isTransactionActive()) {
            throw new LogicException('A transaction is already open.');
        }

        $person = VaultClientTables::personKey($userId);
        $connection->executeStatement($connection->getDatabasePlatform() instanceof AbstractMySQLPlatform
            ? 'INSERT IGNORE INTO ' . $this->tables->locks . ' (person_key, version) VALUES (?, 0)'
            : 'INSERT INTO ' . $this->tables->locks . ' (person_key, version) VALUES (?, 0) ON CONFLICT DO NOTHING', [$person]);

        $connection->beginTransaction();
        try {
            $refusal = $this->countLocked($connection, $person, $itemId, $kind);
            $connection->commit();

            return $refusal;
        } catch (Throwable $exception) {
            self::abandon($connection);

            throw $exception;
        }
    }

    /**
     * @return array{0: string, 1: int}|null
     */
    private function countLocked(Connection $connection, string $person, string $itemId, string $kind): ?array
    {
        if ((int) $connection->executeStatement('UPDATE ' . $this->tables->locks . ' SET version = version + 1 WHERE person_key = ?', [$person]) !== 1) {
            throw new LogicException('The lock row is gone.');
        }

        // The time after the wait, not before it.
        $now  = ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp();
        $used = [];
        foreach ($connection->fetchAllAssociative('SELECT item_id, used_at FROM ' . $this->tables->uses . ' WHERE person_key = ? AND kind = ?', [$person, $kind]) as $row) {
            $used[(string) $row['item_id']] = (int) $row['used_at'];
        }
        $before = $used[$itemId] ?? null;
        unset($used[$itemId]);

        $refusal = null;
        foreach (self::WINDOWS as $window => $seconds) {
            $wait = self::wait($used, $this->limits[$kind][$window], $seconds, $now);
            if ($wait > ($refusal[1] ?? 0)) {
                $refusal = [$window, $wait];
            }
        }
        if ($refusal !== null) {
            return $refusal;
        }

        if ($before === null) {
            $connection->insert($this->tables->uses, ['person_key' => $person, 'kind' => $kind, 'item_id' => $itemId, 'used_at' => $now]);
        } else {
            $connection->update($this->tables->uses, ['used_at' => max($before, $now)], ['person_key' => $person, 'kind' => $kind, 'item_id' => $itemId]);
        }
        $connection->executeStatement('DELETE FROM ' . $this->tables->uses . ' WHERE person_key = ? AND used_at <= ?', [$person, $now - VaultClientTables::KEEP_SECONDS]);

        return null;
    }

    /**
     * Seconds until one more item fits in the window; 0 when it fits now.
     *
     * @param array<string, int> $others item id => time of the last use, without the item that is asked for
     */
    private static function wait(array $others, int $limit, int $seconds, int $now): int
    {
        $inside = array_values(array_filter($others, static fn (int $usedAt): bool => $usedAt > $now - $seconds));
        if (count($inside) < $limit) {
            return 0;
        }

        sort($inside);

        return max(1, $inside[count($inside) - $limit] + $seconds - $now);
    }

    /**
     * Rolls back; a connection that cannot is closed, so no later request works in this transaction.
     */
    private static function abandon(Connection $connection): void
    {
        try {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
        } catch (Throwable) {
            $connection->close();
        }
    }
}
