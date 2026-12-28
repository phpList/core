<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Repository;

use DateTime;
use Doctrine\ORM\Query;
use PhpList\Core\Domain\Common\Repository\AbstractRepository;
use PhpList\Core\Domain\Common\Repository\CursorPaginationTrait;
use PhpList\Core\Domain\Common\Repository\Interfaces\PaginatableRepositoryInterface;
use PhpList\Core\Domain\Messaging\Model\SendProcess;

class SendProcessRepository extends AbstractRepository implements PaginatableRepositoryInterface
{
    use CursorPaginationTrait;

    public function deleteByPage(string $page): void
    {
        $this->createQueryBuilder('sp')
            ->delete()
            ->where('sp.page = :page')
            ->setParameter('page', $page)
            ->getQuery()
            ->execute();
    }

    public function countAliveByPage(string $page): int
    {
        return (int)$this->createQueryBuilder('sp')
            ->select('COUNT(sp.id)')
            ->where('sp.page = :page')
            ->andWhere('sp.alive > 0')
            ->setParameter('page', $page)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findNewestAlive(string $page): ?SendProcess
    {
        // Polled while waiting for another process, which renews its row with a DQL update: refresh an already
        // managed instance, otherwise its stale updatedAt makes a live process look old enough to be taken over.
        return $this->createQueryBuilder('sp')
            ->where('sp.page = :page')
            ->andWhere('sp.alive > 0')
            ->setParameter('page', $page)
            ->orderBy('sp.started', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getOneOrNullResult();
    }

    public function markDeadById(int $id): void
    {
        $this->createQueryBuilder('sp')
            ->update()
            ->set('sp.alive', ':zero')
            ->where('sp.id = :id')
            ->setParameter('zero', 0)
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();
    }

    /**
     * Renews a live process row. A row that was marked dead or deleted is left alone, so it cannot be revived.
     * Returns false when no live row was renewed.
     */
    public function incrementAlive(int $id): bool
    {
        $updated = $this->createQueryBuilder('sp')
            ->update()
            ->set('sp.alive', 'sp.alive + 1')
            ->set('sp.updatedAt', ':now')
            ->where('sp.id = :id')
            ->andWhere('sp.alive > 0')
            ->setParameter('now', new DateTime())
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();

        return $updated > 0;
    }

    public function getAliveValue(int $id): int
    {
        return (int)$this->createQueryBuilder('sp')
            ->select('sp.alive')
            ->where('sp.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getSingleScalarResult();
    }
}
