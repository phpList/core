<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use PhpList\Core\Domain\Configuration\Model\ConfigOption;
use PhpList\Core\Domain\Configuration\Service\Provider\ConfigProvider;
use PhpList\Core\Domain\Messaging\Model\Attachment;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mime\Email;

class AttachmentLinkBuilder
{
    public function __construct(
        private readonly AttachmentDownloadTokenService $tokenService,
        private readonly SubscriberRepository $subscriberRepository,
        private readonly ConfigProvider $configProvider,
        #[Autowire('%app.parallel_use_with_phplist3%')]
        private readonly bool $parallelUseWithPhpList3,
        #[Autowire('%messaging.attachment.download_url%')]
        private readonly string $attachmentDownloadUrl,
        #[Autowire('%app.public_schema%')]
        private readonly string $publicSchema = 'https',
    ) {
    }

    /**
     * Link to a text-format attachment. When running in parallel with phplist3 the link points to its dl.php with the
     * subscriber's uniqid, like phplist3 does. phplist3 cannot serve forwarded campaigns, so those always get our own
     * signed link, like all links when not running in parallel.
     */
    public function build(Email $email, Attachment $att, bool $forwarded): string
    {
        $attachmentId = (int) $att->getId();
        $scope = Attachment::FORWARD;

        if (!$forwarded) {
            $subscriber = $this->subscriberRepository->findOneByEmail($email->getTo()[0]->getAddress());
            // a recipient that is not a subscriber (e.g. a test message) gets the per-attachment forward token
            if ($subscriber !== null && $subscriber->getUniqueId() !== '') {
                $scope = $subscriber->getUniqueId();
            }

            if ($scope !== Attachment::FORWARD && $this->parallelUseWithPhpList3) {
                return sprintf(
                    '%s://%s%s/dl.php?id=%d&uid=%s',
                    $this->publicSchema,
                    $this->configProvider->getValue(ConfigOption::Website),
                    $this->configProvider->getValue(ConfigOption::PageRoot),
                    $attachmentId,
                    rawurlencode($scope)
                );
            }
        }

        $token = $this->tokenService->create($attachmentId, $scope);

        return $this->attachmentDownloadUrl . '/' . $attachmentId . '/?uid=' . urlencode($token);
    }
}
