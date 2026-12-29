<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Identity\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * This class provides functions for working with secure hashes.
 *
 * @author Oliver Klee <oliver@phplist.com>
 */
class HashGenerator
{
    /**
     * phplist3's algorithm (its default HASH_ALGO). Older password hashes in the database may still use it, and it is
     * the only one used when running in parallel with phplist3.
     *
     * @var string
     */
    const LEGACY_PASSWORD_HASH_ALGORITHM = 'sha256';

    public function __construct(
        #[Autowire('%app.parallel_use_with_phplist3%')]
        private readonly bool $parallelUseWithPhpList3,
    ) {
    }

    /**
     * phplist3 cannot verify `password_hash()` hashes, so when both use the same database the password is hashed
     * the way phplist3 does; otherwise the administrator could no longer log in there.
     */
    public function createPasswordHash(string $plainTextPassword): string
    {
        if ($this->parallelUseWithPhpList3) {
            return hash(static::LEGACY_PASSWORD_HASH_ALGORITHM, $plainTextPassword);
        }

        return password_hash($plainTextPassword, PASSWORD_DEFAULT);
    }

    /**
     * Checks a plaintext password against a stored hash.
     *
     * Accepts both `password_hash()` hashes and those of phplist3's unsalted sha256-based scheme, regardless of
     * which of the two is used for new passwords, so administrators with pre-existing hashes can still log in.
     */
    public function verifyPassword(string $plainTextPassword, string $hash): bool
    {
        if (password_verify($plainTextPassword, $hash)) {
            return true;
        }

        return $this->isLegacyHash($hash)
            && hash_equals(hash(static::LEGACY_PASSWORD_HASH_ALGORITHM, $plainTextPassword), $hash);
    }

    /**
     * Checks whether $hash was created by phplist3's unsalted sha256-based scheme rather than by `password_hash()`.
     */
    public function isLegacyHash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1;
    }

    /**
     * Checks whether $hash uses another scheme than {@see createPasswordHash()} currently does. In parallel use this
     * is the case for `password_hash()` hashes, which lock the administrator out of phplist3.
     */
    public function needsRehash(string $hash): bool
    {
        return $this->isLegacyHash($hash) !== $this->parallelUseWithPhpList3;
    }
}
