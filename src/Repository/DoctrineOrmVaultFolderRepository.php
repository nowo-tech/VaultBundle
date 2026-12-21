<?php

declare(strict_types=1);

namespace Nowo\VaultBundle\Repository;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Nowo\VaultBundle\Entity\VaultFolder;
use Nowo\VaultBundle\Internal\VaultRowLock;
use Nowo\VaultBundle\Support\VaultUserReferenceResolverInterface;
use SortDirection;

/**
 * Doctrine ORM implementation of the vault folder repository.
 */
final readonly class DoctrineOrmVaultFolderRepository implements VaultFolderRepositoryInterface, VaultScopeFolderRepositoryInterface
{
    use BindsVaultUserTrait;
    use ResolvesEntityManagerTrait;

    /**
     * Creates the repository with the entity manager and an optional registry / manager name.
     */
    public function __construct(
        private EntityManagerInterface $entityManager,
        private ?ManagerRegistry $registry = null,
        private ?string $managerName = null,
        private ?VaultUserReferenceResolverInterface $users = null,
    ) {
    }

    /**
     * Persists and flushes the folder.
     */
    public function save(VaultFolder $folder): void
    {
        $this->em()->persist($folder);
        $this->em()->flush();
    }

    /**
     * Removes and flushes the folder.
     */
    public function remove(VaultFolder $folder): void
    {
        $this->em()->remove($folder);
        $this->em()->flush();
    }

    /**
     * Finds a folder by id.
     */
    public function findById(string $id): ?VaultFolder
    {
        return VaultRowLock::isReadableId($id) ? $this->em()->find(VaultFolder::class, $id) : null;
    }

    /**
     * Returns the creator's folders, optionally including trashed ones.
     */
    public function findByCreator(object $creator, bool $includeDeleted = false): array
    {
        $qb = $this->em()->createQueryBuilder()
            ->select('f')
            ->from(VaultFolder::class, 'f')
            ->where('f.creator = :creator')
            ->setParameter('creator', $this->userParameter($creator))
            ->orderBy('f.name', SortDirection::Ascending);

        if (!$includeDeleted) {
            $qb->andWhere('f.deletedAt IS NULL');
        }

        /* @var list<VaultFolder> */
        return $qb->getQuery()->getResult();
    }

    /**
     * Returns the creator's trashed folders.
     */
    public function findDeletedByCreator(object $creator): array
    {
        /* @var list<VaultFolder> */
        return $this->em()->createQueryBuilder()
            ->select('f')
            ->from(VaultFolder::class, 'f')
            ->where('f.creator = :creator')
            ->andWhere('f.deletedAt IS NOT NULL')
            ->setParameter('creator', $this->userParameter($creator))
            ->orderBy('f.deletedAt', SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }

    /**
     * The scope's active folders, by name (1.16.0).
     */
    public function findByScope(string $scope): array
    {
        /* @var list<VaultFolder> */
        return $this->em()->createQueryBuilder()
            ->select('f')
            ->from(VaultFolder::class, 'f')
            ->where('f.ownerScope = :scope')
            ->andWhere('f.deletedAt IS NULL')
            ->setParameter('scope', $scope)
            ->orderBy('f.name', SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }
}
