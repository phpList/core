<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Repository;

use DateTimeInterface;
use InvalidArgumentException;
use PhpList\Core\Domain\Common\Model\Filter\FilterRequestInterface;
use PhpList\Core\Domain\Common\Model\PaginatedResult;
use PhpList\Core\Domain\Common\Repository\AbstractRepository;
use PhpList\Core\Domain\Common\Repository\CursorPaginationTrait;
use PhpList\Core\Domain\Common\Repository\Interfaces\PaginatableRepositoryInterface;
use PhpList\Core\Domain\Messaging\Model\Bounce;
use PhpList\Core\Domain\Messaging\Model\Filter\UserMessageBounceFilter;
use PhpList\Core\Domain\Messaging\Model\Message;
use PhpList\Core\Domain\Messaging\Model\UserMessage;
use PhpList\Core\Domain\Messaging\Model\UserMessageBounce;
use PhpList\Core\Domain\Messaging\Repository\Interfaces\UserMessageBounceReaderInterface;
use PhpList\Core\Domain\Messaging\Repository\Interfaces\UserMessageBounceReportReaderInterface;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Model\Subscription;

class UserMessageBounceRepository extends AbstractRepository implements
    PaginatableRepositoryInterface,
    UserMessageBounceReaderInterface,
    UserMessageBounceReportReaderInterface
{
    use CursorPaginationTrait;

    /**
     * @return PaginatedResult<UserMessageBounce>
     * @throws InvalidArgumentException
     */
    public function getFilteredAfterId(FilterRequestInterface $filter): PaginatedResult
    {
        if (!$filter instanceof UserMessageBounceFilter) {
            throw new InvalidArgumentException('Expected UserMessageBounceFilter.');
        }

        $lastId = $filter->getLastId();
        $limit = $filter->getLimit();
        $queryBuilder = $this->createQueryBuilder('umb');

        if ($filter->getUserId() !== null) {
            $queryBuilder->andWhere('umb.userId = :userId')
                ->setParameter('userId', $filter->getUserId());
        }

        if ($filter->getMessageId() !== null) {
            $queryBuilder->andWhere('umb.messageId = :messageId')
                ->setParameter('messageId', $filter->getMessageId());
        }

        if ($filter->getBounceId() !== null) {
            $queryBuilder->andWhere('umb.bounceId = :bounceId')
                ->setParameter('bounceId', $filter->getBounceId());
        }

        if ($filter->getDateFrom() !== null) {
            $queryBuilder->andWhere('umb.createdAt >= :dateFrom')
                ->setParameter('dateFrom', $filter->getDateFrom());
        }

        $countQb = clone $queryBuilder;
        $total = (int) $countQb
            ->select('COUNT(DISTINCT umb.id)')
            ->getQuery()
            ->getSingleScalarResult();

        /** @var list<UserMessageBounce> $items */
        $items = $queryBuilder
            ->andWhere('umb.id > :lastId')
            ->setParameter('lastId', $lastId)
            ->orderBy('umb.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();

        return new PaginatedResult(
            items: $items,
            total: $total,
            limit: $limit,
            lastId: $items !== [] ? $items[array_key_last($items)]->getId() : $lastId,
        );
    }

    /** @return UserMessageBounce[] */
    public function getByUserId(int $userId): array
    {
        return $this->createQueryBuilder('umb')
            ->andWhere('umb.userId = :userId')
            ->setParameter('userId', $userId)
            ->orderBy('umb.id', 'DESC')
            ->setMaxResults(UserMessageBounce::MAX_RESULTS_BY_USER)
            ->getQuery()
            ->getResult();
    }

    public function getCountByMessageId(int $messageId): int
    {
        return (int) $this->createQueryBuilder('umb')
            ->select('COUNT(umb.id)')
            ->where('umb.messageId = :messageId')
            ->setParameter('messageId', $messageId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @param int[] $messageIds
     * @return array<int,int> bounce counts keyed by message id
     */
    public function getCountByMessageIds(array $messageIds): array
    {
        if (empty($messageIds)) {
            return [];
        }

        $rows = $this->createQueryBuilder('umb')
            ->select('umb.messageId AS messageId, COUNT(umb.id) AS cnt')
            ->where('umb.messageId IN (:ids)')
            ->setParameter('ids', $messageIds)
            ->groupBy('umb.messageId')
            ->getQuery()
            ->getResult();

        $result = [];
        foreach ($rows as $row) {
            $result[(int) $row['messageId']] = (int) $row['cnt'];
        }
        return $result;
    }

    /**
     * Returns bounce totals per subscriber for a specific list.
     * This matches the legacy list bounces data shape.
     *
     * @return array<int, array{
     *   subscriber_id: int,
     *   email: string,
     *   confirmed: bool,
     *   blacklisted: bool,
     *   total_bounces: int
     * }>
     */
    public function getListBounceTotals(int $listId): array
    {
        $rows = $this->getEntityManager()
            ->createQueryBuilder()
            ->select(
                'subscriber.id AS subscriberId',
                'subscriber.email AS email',
                'subscriber.confirmed AS confirmed',
                'subscriber.blacklisted AS blacklisted',
                'COUNT(umb.id) AS totalBounces'
            )
            ->from(Subscriber::class, 'subscriber')
            ->innerJoin(Subscription::class, 'subscription', 'ON', 'subscription.subscriber = subscriber')
            ->innerJoin(UserMessageBounce::class, 'umb', 'ON', 'umb.userId = subscriber.id')
            ->where('IDENTITY(subscription.subscriberList) = :listId')
            ->setParameter('listId', $listId)
            ->groupBy('subscriber.id, subscriber.email, subscriber.confirmed, subscriber.blacklisted')
            ->orderBy('subscriber.id', 'ASC')
            ->getQuery()
            ->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'subscriber_id' => (int) $row['subscriberId'],
                'email' => (string) $row['email'],
                'confirmed' => (bool) $row['confirmed'],
                'blacklisted' => (bool) $row['blacklisted'],
                'total_bounces' => (int) $row['totalBounces'],
            ],
            $rows
        );
    }

    /**
     * Returns bounce totals grouped by campaign, matching legacy msgbounces listing data.
     *
     * @param int|null $ownerId Limit results to campaigns owned by this admin when provided.
     * @return array<int, array{message_id: int, subject: string, total_bounces: int}>
     */
    public function getCampaignBounceTotals(?int $ownerId = null): array
    {
        $queryBuilder = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('m.id AS messageId', 'm.content.subject AS subject', 'COUNT(umb.bounceId) AS totalBounces')
            ->from(Message::class, 'm')
            ->innerJoin(UserMessageBounce::class, 'umb', 'ON', 'umb.messageId = m.id')
            ->groupBy('m.id, m.content.subject')
            ->orderBy('m.id', 'ASC');

        if ($ownerId !== null) {
            $queryBuilder
                ->andWhere('IDENTITY(m.owner) = :ownerId')
                ->setParameter('ownerId', $ownerId);
        }

        /** @var array<int, array{messageId: string|int, subject: string, totalBounces: string|int}> $rows */
        $rows = $queryBuilder->getQuery()->getArrayResult();

        return array_map(
            static fn (array $row): array => [
                'message_id' => (int) $row['messageId'],
                'subject' => $row['subject'],
                'total_bounces' => (int) $row['totalBounces'],
            ],
            $rows
        );
    }

    /**
     * Counts bounces between two dates.
     *
     * @param DateTimeInterface $start
     * @param DateTimeInterface $end
     * @return int
     */
    public function countBetween(DateTimeInterface $start, DateTimeInterface $end): int
    {
        return (int) $this->createQueryBuilder('umb')
            ->select('COUNT(umb.id)')
            ->where('umb.createdAt >= :start')
            ->andWhere('umb.createdAt <= :end')
            ->setParameter('start', $start)
            ->setParameter('end', $end)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function existsByMessageIdAndUserId(int $messageId, int $subscriberId): bool
    {
        return (bool) $this->createQueryBuilder('umb')
            ->select('1')
            ->where('umb.messageId = :messageId')
            ->andWhere('umb.userId = :userId')
            ->setParameter('messageId', $messageId)
            ->setParameter('userId', $subscriberId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @return array<int, array{umb: UserMessageBounce, bounce: Bounce}>
     */
    public function getPaginatedWithJoinNoRelation(int $fromId, int $limit): array
    {
        $entityManager = $this->getEntityManager();

        // links whose bounce is missing are skipped, so a scanned page can yield no rows while later pages still
        // do: keep scanning until rows are found or the links are exhausted, so callers never mistake an empty
        // filtered page for the end of the data
        while (true) {
            /** @var UserMessageBounce[] $links */
            $links = $entityManager->createQueryBuilder()
                ->select('umb')
                ->from(UserMessageBounce::class, 'umb')
                ->where('umb.id > :id')
                ->setParameter('id', $fromId)
                ->orderBy('umb.id', 'ASC')
                ->setMaxResults($limit)
                ->getQuery()
                ->getResult();
            if ($links === []) {
                return [];
            }

            // selecting both entities through an entity join does not give keyed rows in Doctrine, so load the
            // bounces of this batch separately and combine them (inner join semantics: links without bounce are
            // skipped)
            $bounceIds = array_values(array_unique(array_map(
                static fn(UserMessageBounce $umb) => $umb->getBounceId(),
                $links
            )));
            $bouncesById = [];
            /** @var Bounce[] $bounces */
            $bounces = $entityManager->createQueryBuilder()
                ->select('b')
                ->from(Bounce::class, 'b')
                ->where('b.id IN (:ids)')
                ->setParameter('ids', $bounceIds)
                ->getQuery()
                ->getResult();
            foreach ($bounces as $bounce) {
                $bouncesById[$bounce->getId()] = $bounce;
            }

            $rows = [];
            foreach ($links as $link) {
                if (isset($bouncesById[$link->getBounceId()])) {
                    $rows[] = ['umb' => $link, 'bounce' => $bouncesById[$link->getBounceId()]];
                }
            }

            if ($rows !== [] || count($links) < $limit) {
                return $rows;
            }

            $fromId = $links[array_key_last($links)]->getId();
        }
    }

    /**
     * @return array<int, array{
     *   um: UserMessage,
     *   umb: UserMessageBounce|null,
     *   b: Bounce|null
     * }>
     */
    public function getUserMessageHistoryWithBounces(Subscriber $subscriber): array
    {
        // Entity joins on unrelated entities hydrate unpredictably in Doctrine (flat, de-duplicated lists),
        // so fetch the three parts separately and combine them like the legacy left join does:
        // one row per sent message and per bounce on it, or one row with null bounce data.
        $entityManager = $this->getEntityManager();

        /** @var UserMessage[] $userMessages */
        $userMessages = $entityManager->createQueryBuilder()
            ->select('um')
            ->from(UserMessage::class, 'um')
            ->where('um.user = :userId')
            ->andWhere('um.status = :status')
            ->setParameter('userId', $subscriber->getId())
            ->setParameter('status', 'sent')
            ->orderBy('um.createdAt', 'DESC')
            ->getQuery()
            ->getResult();
        if ($userMessages === []) {
            return [];
        }

        /** @var UserMessageBounce[] $links */
        $links = $entityManager->createQueryBuilder()
            ->select('umb')
            ->from(UserMessageBounce::class, 'umb')
            ->where('umb.userId = :userId')
            ->setParameter('userId', $subscriber->getId())
            ->getQuery()
            ->getResult();

        $bouncesById = [];
        $bounceIds = array_values(
            array_unique(array_map(static fn(UserMessageBounce $umb) => $umb->getBounceId(), $links))
        );
        if ($bounceIds !== []) {
            /** @var Bounce[] $bounces */
            $bounces = $entityManager->createQueryBuilder()
                ->select('b')
                ->from(Bounce::class, 'b')
                ->where('b.id IN (:ids)')
                ->setParameter('ids', $bounceIds)
                ->getQuery()
                ->getResult();
            foreach ($bounces as $bounce) {
                $bouncesById[$bounce->getId()] = $bounce;
            }
        }

        $linksByMessage = [];
        foreach ($links as $link) {
            $linksByMessage[$link->getMessageId()][] = $link;
        }

        $rows = [];
        foreach ($userMessages as $userMessage) {
            $messageLinks = $linksByMessage[$userMessage->getMessage()->getId()] ?? [];
            if ($messageLinks === []) {
                $rows[] = ['um' => $userMessage, 'umb' => null, 'b' => null];
                continue;
            }
            foreach ($messageLinks as $link) {
                $rows[] = ['um' => $userMessage, 'umb' => $link, 'b' => $bouncesById[$link->getBounceId()] ?? null];
            }
        }

        return $rows;
    }
}
