<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Internal;

use DateTimeImmutable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Nowo\TransactionContract\TransientStorageFailure;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Entity\VaultGrant;
use Nowo\VaultBundle\Entity\VaultItem;
use Nowo\VaultBundle\Enum\VaultPermission;
use Nowo\VaultBundle\Enum\VaultResourceType;

use function ksort;
use function mb_check_encoding;
use function str_contains;

/**
 * Loads one vault row by exact id for a 2.1 command (audit YF-L1). Inside a write unit the row is read with
 * `SELECT … FOR UPDATE` and the managed entity refreshed from it: a concurrent write waits, then this call sees the
 * committed row, and a row deleted meanwhile is **not found** (an `EntityManager::refresh()` of a vanished row does
 * nothing in ORM 3). Outside a transaction it is a plain read. Stateless.
 *
 * @internal
 */
final class VaultRowLock
{
    /**
     * The row with exactly this id (byte for byte), or null. With `$lock` false it is a plain read, also inside a
     * transaction (2.9.0: a read that must not lock).
     *
     * @template T of VaultItem|VaultFolder
     *
     * @param class-string<T> $class
     *
     * @return T|null
     */
    public static function find(EntityManagerInterface $entityManager, string $class, string $id, bool $lock = true): ?object
    {
        if (!self::isReadableId($id)) {
            return null;
        }

        $query = $entityManager->createQueryBuilder()
            ->select('r')
            ->from($class, 'r')
            ->where('r.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true);
        if ($lock && $entityManager->getConnection()->isTransactionActive()) {
            $query->setLockMode(LockMode::PESSIMISTIC_WRITE);
        }

        foreach ($query->getResult() as $row) {
            // Exact id (REQ-SEC-006): a case or padding variant the database matched is not this row.
            if ($row instanceof $class && $row->getId() === $id) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Reads the grants of the item and of the folders again into the managed entities (2.9.0). The client calls check
     * access once before the lock; without this, the check under the lock would see the permission and expiry of that
     * first read. Call it right after the row locks.
     *
     * Inside a transaction of the application a plain read may answer from an older snapshot (MySQL and MariaDB,
     * `REPEATABLE READ`), and so would every later read of the access guard. There the grants are also read with a shared
     * lock, which always gives the committed rows: when the two differ, nothing in this transaction can decide, and the
     * application must repeat it.
     *
     * @param list<string> $folderIds
     *
     * @throws TransientStorageFailure when the transaction does not see the grants as they are now
     */
    public static function refreshGrants(EntityManagerInterface $entityManager, ?string $itemId, array $folderIds): void
    {
        $nested = $entityManager->getConnection()->getTransactionNestingLevel() > 1;
        foreach ([[VaultResourceType::Item, $itemId === null ? [] : [$itemId]], [VaultResourceType::Folder, $folderIds]] as [$type, $ids]) {
            if ($ids === []) {
                continue;
            }

            $grants = $entityManager->createQueryBuilder()
                ->from(VaultGrant::class, 'g')
                ->where('g.resourceType = :type')
                ->andWhere('g.resourceId IN (:ids)')
                ->setParameter('type', $type)
                ->setParameter('ids', $ids);
            $committed = [];
            if ($nested) {
                /** @var list<array{id: string, permission: VaultPermission, expiresAt: DateTimeImmutable|null}> $rows */
                $rows = (clone $grants)->select('g.id', 'g.permission', 'g.expiresAt')->getQuery()->setLockMode(LockMode::PESSIMISTIC_READ)->getArrayResult();
                foreach ($rows as $row) {
                    $committed[$row['id']] = [$row['permission'], $row['expiresAt']?->getTimestamp()];
                }
            }

            /** @var list<VaultGrant> $entities */
            $entities = $grants->select('g')->getQuery()->setHint(Query::HINT_REFRESH, true)->getResult();
            if ($nested) {
                $seen = [];
                foreach ($entities as $grant) {
                    $seen[$grant->getId()] = [$grant->getPermission(), $grant->getExpiresAt()?->getTimestamp()];
                }
                ksort($committed);
                ksort($seen);
                if ($seen !== $committed) {
                    throw new TransientStorageFailure();
                }
            }
        }
    }

    /**
     * Whether a database can hold this id at all. PostgreSQL answers an id that is not UTF-8 or has a NUL byte with an
     * error, which would tell it apart from an unknown one (2.9.0). MySQL and MariaDB ignore a NUL byte when they compare,
     * so they would find the row of another id.
     */
    public static function isReadableId(string $id): bool
    {
        return $id !== '' && !str_contains($id, "\0") && mb_check_encoding($id, 'UTF-8');
    }
}
