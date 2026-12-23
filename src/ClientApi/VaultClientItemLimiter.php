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
use Nowo\VaultBundle\Event\VaultRevealThrottledEvent;
use Nowo\VaultBundle\Exception\VaultItemLimitReachedException;
use Nowo\VaultBundle\Exception\VaultItemLimitUnavailableException;
use Nowo\VaultBundle\Exception\VaultRevealRefusedException;
use Nowo\VaultBundle\Internal\VaultClientOriginStack;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

use function array_filter;
use function array_values;
use function bin2hex;
use function count;
use function max;
use function random_bytes;
use function sort;

/**
 * The exact limit on different items a person opens through API clients (2.10.0), over all devices and sessions, and
 * (2.11.0, `client_api.secret_access_rate_limit`) the budget of client requests that open values, apart from the web one:
 * every request counts there, the same item again too. Both are counted together: a refused request counts in neither.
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

    /**
     * 2.11.0: one row per client request that opened values, under a random key, kept for the budget's window. Not a
     * kind of item limit: {@see self::take()} counts it with every kind.
     */
    public const KIND_SECRET_ACCESS = VaultClientTables::KIND_SECRET_ACCESS;

    private const WINDOWS = ['hour' => 3600, 'day' => VaultClientTables::KEEP_SECONDS];

    /**
     * @param array<string, array{hour: int, day: int}> $limits kind => different items per window
     * @param array{max_requests: int, window_seconds: int}|null $secretAccess 2.11.0: the client budget of requests that
     *                                                                         open values; null: none (the web budget counts them)
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private VaultClientTables $tables,
        private array $limits,
        private ?EventDispatcherInterface $eventDispatcher = null,
        private ?VaultClientOriginStack $origins = null,
        private ?ClockInterface $clock = null,
        private ?LoggerInterface $logger = null,
        private ?array $secretAccess = null,
    ) {
    }

    /**
     * 2.11.0: whether the requests counted here have a budget of their own (`client_api.secret_access_rate_limit`).
     */
    public function hasSecretAccessBudget(): bool
    {
        return $this->secretAccess !== null;
    }

    /**
     * Counts the item for the person, once per window however often it is opened.
     *
     * @throws VaultItemLimitReachedException when the item would be one too many; nothing was counted
     * @throws VaultRevealRefusedException `THROTTLED` (2.11.0) when the client budget of the window is spent; nothing was counted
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

        [$limit, $window, $retryAfter] = $refusal;
        if ($limit === self::KIND_SECRET_ACCESS) {
            $this->throttled($userId, $itemId, $retryAfter);
        }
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
     * The client budget is spent: REVEAL_THROTTLED, as the vault's other budgets.
     */
    private function throttled(string $userId, string $itemId, int $retryAfter): never
    {
        $window = VaultRevealThrottledEvent::WINDOW_CLIENT_SECRET_ACCESS;
        $this->logger?->warning('Vault reveal throttled.', ['bundle' => 'nowo_vault', 'action' => 'reveal_throttled', 'user_id' => $userId, 'item_id' => $itemId, 'window' => $window]);
        try {
            $this->eventDispatcher?->dispatch(new VaultRevealThrottledEvent($userId, $itemId, $window, $this->origins?->current()), VaultEvents::REVEAL_THROTTLED);
        } catch (Throwable $exception) {
            // The refusal stands, whatever the listener does.
            $this->logger?->error('A listener of a throttled vault reveal failed.', ['bundle' => 'nowo_vault', 'action' => 'reveal_throttled', 'exception' => $exception::class]);
        }

        throw new VaultRevealRefusedException(VaultRevealRefusedException::THROTTLED, $window, $retryAfter);
    }

    /**
     * @return array{0: string, 1: string, 2: int}|null what is full (the kind, or {@see self::KIND_SECRET_ACCESS}), the window
     *                                                  and the seconds to wait; null when the request was counted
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
     * @return array{0: string, 1: string, 2: int}|null
     */
    private function countLocked(Connection $connection, string $person, string $itemId, string $kind): ?array
    {
        if ((int) $connection->executeStatement('UPDATE ' . $this->tables->locks . ' SET version = version + 1 WHERE person_key = ?', [$person]) !== 1) {
            throw new LogicException('The lock row is gone.');
        }

        // The time after the wait, not before it.
        $now     = ($this->clock?->now() ?? new DateTimeImmutable())->getTimestamp();
        $used    = [];
        $secrets = [];
        // A plain read under the lock: no shared or locking read before the inserts below (MySQL, MariaDB).
        foreach ($connection->fetchAllAssociative('SELECT kind, item_id, used_at FROM ' . $this->tables->uses . ' WHERE person_key = ? AND kind IN (?, ?)', [$person, $kind, self::KIND_SECRET_ACCESS]) as $row) {
            if ((string) $row['kind'] === self::KIND_SECRET_ACCESS) {
                $secrets[(string) $row['item_id']] = (int) $row['used_at'];
            } else {
                $used[(string) $row['item_id']] = (int) $row['used_at'];
            }
        }
        $before = $used[$itemId] ?? null;
        unset($used[$itemId]);

        $refusal = null;
        foreach (self::WINDOWS as $window => $seconds) {
            $wait = self::wait($used, $this->limits[$kind][$window], $seconds, $now);
            if ($wait > ($refusal[2] ?? 0)) {
                $refusal = [$kind, $window, $wait];
            }
        }
        if ($refusal !== null) {
            return $refusal;
        }
        $budget = $this->secretAccess;
        if ($budget !== null) {
            $wait = self::wait($secrets, $budget['max_requests'], $budget['window_seconds'], $now);
            if ($wait > 0) {
                return [self::KIND_SECRET_ACCESS, VaultRevealThrottledEvent::WINDOW_CLIENT_SECRET_ACCESS, $wait];
            }
        }

        if ($before === null) {
            $connection->insert($this->tables->uses, ['person_key' => $person, 'kind' => $kind, 'item_id' => $itemId, 'used_at' => $now]);
        } else {
            $connection->update($this->tables->uses, ['used_at' => max($before, $now)], ['person_key' => $person, 'kind' => $kind, 'item_id' => $itemId]);
        }
        if ($budget !== null) {
            // A random key: the row says when, not what.
            $connection->insert($this->tables->uses, ['person_key' => $person, 'kind' => self::KIND_SECRET_ACCESS, 'item_id' => bin2hex(random_bytes(16)), 'used_at' => $now]);
        }
        $connection->executeStatement(
            'DELETE FROM ' . $this->tables->uses . ' WHERE person_key = ? AND (used_at <= ? OR (kind = ? AND used_at <= ?))',
            [$person, $now - VaultClientTables::KEEP_SECONDS, self::KIND_SECRET_ACCESS, $now - ($budget['window_seconds'] ?? 0)],
        );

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
