<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use PhpList\Core\Domain\Messaging\Model\Attachment;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Creates and verifies the `uid` of attachment download links.
 *
 * The token is `<scope>.<hmac>`. The scope is the unique id of the subscriber the campaign was sent to (the same
 * secret phplist3's dl.php uses) or `forwarded` for forwarded campaigns. The HMAC covers the attachment id as well
 * as the scope, signed with the application secret, so a token only works for the attachment it was issued for.
 * Rotating the secret invalidates the links of already sent campaigns.
 */
class AttachmentDownloadTokenService
{
    public function __construct(#[Autowire('%app.secret%')] private readonly string $secret)
    {
    }

    public function create(int $attachmentId, string $scope): string
    {
        return $scope . '.' . $this->sign($attachmentId, $scope);
    }

    /** Returns the scope of a valid token for the attachment, or null when the token is malformed or forged. */
    public function verify(int $attachmentId, string $token): ?string
    {
        $separator = strrpos($token, '.');
        if ($separator === false || $separator === 0) {
            return null;
        }

        $scope = substr($token, 0, $separator);
        $signature = substr($token, $separator + 1);

        return hash_equals($this->sign($attachmentId, $scope), $signature) ? $scope : null;
    }

    public function isForwardScope(string $scope): bool
    {
        return $scope === Attachment::FORWARD;
    }

    private function sign(int $attachmentId, string $scope): string
    {
        return hash_hmac('sha256', sprintf('attachment:%d:%s', $attachmentId, $scope), $this->secret);
    }
}
