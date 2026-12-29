<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Identity\Repository;

use PhpList\Core\Domain\Common\Repository\AbstractRepository;
use PhpList\Core\Domain\Common\Repository\CursorPaginationTrait;
use PhpList\Core\Domain\Common\Repository\Interfaces\PaginatableRepositoryInterface;
use PhpList\Core\Domain\Identity\Model\Administrator;
use PhpList\Core\Domain\Identity\Service\HashGenerator;

/**
 * Repository for Administrator models.
 *
 * @author Oliver Klee <oliver@phplist.com>
 */
class AdministratorRepository extends AbstractRepository implements PaginatableRepositoryInterface
{
    use CursorPaginationTrait;

    private HashGenerator $hashGenerator;

    /** Doctrine creates the repository, so the service cannot be injected through the constructor. */
    public function setHashGenerator(HashGenerator $hashGenerator): void
    {
        $this->hashGenerator = $hashGenerator;
    }

    /**
     * Finds the Administrator with the given login credentials. Returns null if there is no match,
     * i.e., if the login credentials are incorrect.
     *
     * This also checks that the administrator is a superuser.
     *
     * @param string $loginName
     * @param string $plainTextPassword
     *
     * @return Administrator|null
     */
    public function findOneByLoginCredentials(string $loginName, string $plainTextPassword): ?Administrator
    {
        /** @var Administrator|null $administrator */
        $administrator = $this->findOneBy(
            [
                'loginName' => $loginName,
            ]
        );

        $passwordHash = $administrator?->getPasswordHash();
        if ($administrator === null || $passwordHash === null
            || !$this->hashGenerator->verifyPassword($plainTextPassword, $passwordHash)
        ) {
            return null;
        }

        if ($this->hashGenerator->needsRehash($passwordHash)) {
            $administrator->setPasswordHash($this->hashGenerator->createPasswordHash($plainTextPassword));
            $this->save($administrator);
        }

        return $administrator;
    }

    /** @return Administrator[] */
    public function getMessageRelatedAdmins(int $messageId): array
    {
        return $this->createQueryBuilder('a')
            ->select('DISTINCT a')
            ->join('a.ownedLists', 'ag')
            ->join('ag.listMessages', 'lm')
            ->join('lm.message', 'm')
            ->where('m.id = :messageId')
            ->setParameter('messageId', $messageId)
            ->getQuery()
            ->getResult();
    }
}
