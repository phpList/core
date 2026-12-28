<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use GuzzleHttp\Psr7\Utils;
use PhpList\Core\Domain\Messaging\Exception\AttachmentFileNotFoundException;
use PhpList\Core\Domain\Messaging\Exception\SubscriberNotFoundException;
use PhpList\Core\Domain\Messaging\Model\Attachment;
use PhpList\Core\Domain\Messaging\Model\Dto\DownloadableAttachment;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use Psr\Http\Message\StreamInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\MimeTypes;
use Symfony\Contracts\Translation\TranslatorInterface;

class AttachmentDownloadService
{
    public function __construct(
        private readonly SubscriberRepository $subscriberRepository,
        private readonly TranslatorInterface $translator,
        private readonly AttachmentDownloadTokenService $tokenService,
        #[Autowire('%messaging.attachment.repository_path%')]
        private readonly string $attachmentRepositoryPath = '/tmp',
    ) {
    }

    public function getDownloadable(Attachment $attachment, string $uid): DownloadableAttachment
    {
        $this->validateUid($attachment, $uid);

        $original = $attachment->getFilename();
        if ($original === null || $original === '') {
            throw new AttachmentFileNotFoundException(
                $this->translator->trans('Attachment has no filename.')
            );
        }
        $filename = basename($original);
        $filePath = $this->validateFilePath($filename, $original);

        $mimeType = $attachment->getMimeType()
            ?? MimeTypes::getDefault()->guessMimeType($filePath)
            ?? 'application/octet-stream';

        $size = filesize($filePath);
        $size = $size === false ? null : $size;

        /** @var StreamInterface $stream */
        $stream = Utils::streamFor(Utils::tryFopen($filePath, 'rb'));

        return new DownloadableAttachment(
            filename: $filename,
            mimeType: $mimeType,
            size: $size,
            content: $stream,
        );
    }

    /**
     * Only signed tokens (see AttachmentDownloadTokenService) are accepted.
     *
     * Intentional compatibility break: links in campaigns sent before signed tokens were introduced carry the raw
     * subscriber email or the literal `forwarded` as `uid`. They are rejected on purpose, because accepting them
     * would let anyone who knows an email address (or guesses `forwarded`) download the attachment.
     *
     * @throws SubscriberNotFoundException
     */
    private function validateUid(Attachment $attachment, string $uid): void
    {
        $scope = $this->tokenService->verify((int) $attachment->getId(), $uid);
        if ($scope === null) {
            throw new SubscriberNotFoundException();
        }

        if ($this->tokenService->isForwardScope($scope)) {
            return;
        }

        if ($this->subscriberRepository->findOneByUniqueId($scope) === null) {
            throw new SubscriberNotFoundException();
        }
    }

    private function validateFilePath(string $filename, ?string $original): string
    {
        if ($filename === '' || $filename !== $original) {
            throw new AttachmentFileNotFoundException(
                $this->translator->trans('Invalid attachment filename: %filename%', ['%filename%' => $original])
            );
        }

        $baseDir = realpath($this->attachmentRepositoryPath);
        if ($baseDir === false) {
            throw new AttachmentFileNotFoundException('Attachment repository path does not exist.');
        }

        $filePath = $baseDir . DIRECTORY_SEPARATOR . $filename;
        $realPath = realpath($filePath);

        if ($realPath === false ||
            !str_starts_with($realPath, $baseDir . DIRECTORY_SEPARATOR) ||
            !is_file($realPath) ||
            !is_readable($realPath)
        ) {
            throw new AttachmentFileNotFoundException(
                $this->translator->trans('Attachment file not available')
            );
        }

        return $filePath;
    }
}
