<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Exception;

use RuntimeException;

/** The process lock was killed (--force) or taken over as stale by another process, so processing must stop. */
class ProcessLockLostException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Process lock was lost to another process');
    }
}
