<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Repository;

use PhpList\Core\Domain\Common\Repository\AbstractRepository;
use PhpList\Core\Domain\Messaging\Model\Bounce;
use PhpList\Core\Domain\Messaging\Model\BounceRegex;
use PhpList\Core\Domain\Messaging\Model\BounceRegexBounce;

class BounceRegexBounceRepository extends AbstractRepository
{
    public function findRelation(BounceRegex $rule, Bounce $bounce): ?BounceRegexBounce
    {
        return $this->findOneBy([
            'regexId' => $rule->getId(),
            'bounceId' => $bounce->getId(),
        ]);
    }
}
