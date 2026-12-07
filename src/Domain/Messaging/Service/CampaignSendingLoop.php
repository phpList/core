<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use Doctrine\ORM\EntityManagerInterface;
use Generator;
use PhpList\Core\Domain\Analytics\Service\LinkTrackService;
use PhpList\Core\Domain\Messaging\Exception\MessageCacheMissingException;
use PhpList\Core\Domain\Messaging\Model\Dto\MessagePrecacheDto;
use PhpList\Core\Domain\Messaging\Model\Message;
use PhpList\Core\Domain\Messaging\Model\Message\UserMessageStatus;
use PhpList\Core\Domain\Messaging\Model\UserMessage;
use PhpList\Core\Domain\Messaging\Repository\UserMessageRepository;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

/**
 * Iterates campaign recipients, applying the process-time and per-domain rate limits,
 * and delegates the actual per-subscriber send to CampaignEmailSender.
 *
 * @SuppressWarnings("CouplingBetweenObjects")
 */
class CampaignSendingLoop
{
    private const BATCH_SIZE = 200;
    private const SENT = 'sent';
    private const SKIPPED = 'skipped';
    private const THROTTLED = 'throttled';
    private const INVALID = 'invalid';
    private const FAILED = 'failed';

    public function __construct(
        private readonly UserMessageRepository $userMessageRepository,
        private readonly MaxProcessTimeLimiter $timeLimiter,
        private readonly DomainRateLimiter $domainRateLimiter,
        private readonly CacheInterface $cache,
        private readonly CampaignEmailSender $emailSender,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $entityManager,
        private readonly SubscriberRepository $subscriberRepository,
        private readonly LinkTrackService $linkTrackService,
    ) {
    }

    /**
     * @param int[] $subscriberIds recipients, hydrated in batches so memory does not grow with the campaign size
     * @return bool whether the campaign must be run again: processing stopped before exhausting the recipients
     *              (time limit or domain throttle hit), or at least one send failed
     * @throws MessageCacheMissingException if the precached message content has expired from cache
     */
    public function run(Message $campaign, array $subscriberIds, string $cacheKey): bool
    {
        $this->linkTrackService->beginBuffering();
        try {
            return $this->sendToRecipients($campaign, $subscriberIds, $cacheKey);
        } finally {
            $this->linkTrackService->endBuffering();
        }
    }

    /**
     * @param int[] $subscriberIds
     * @throws MessageCacheMissingException
     */
    private function sendToRecipients(Message $campaign, array $subscriberIds, string $cacheKey): bool
    {
        $this->timeLimiter->start();
        $stoppedEarly = false;

        $total = count($subscriberIds);
        $counts = [self::SENT => 0, self::SKIPPED => 0, self::THROTTLED => 0, self::INVALID => 0, self::FAILED => 0];

        $this->logger->info('Campaign send loop starting', [
            'campaign_id' => $campaign->getId(),
            'recipient_count' => $total,
        ]);

        foreach ($this->subscribersInBatches($subscriberIds) as $index => $subscriber) {
            if ($this->timeLimiter->shouldStop()) {
                $stoppedEarly = true;
                $this->logger->info('Campaign send loop stopping: time limit reached', [
                    'campaign_id' => $campaign->getId(),
                    'processed' => $index,
                    'remaining' => $total - $index,
                ]);
                break;
            }

            $counts[$this->processSubscriber($campaign, $subscriber, $cacheKey, $index)]++;
        }

        // a campaign with failed sends is not finished: report it as stopped early so the caller
        // requeues it, and the failed recipients are retried on the next run
        $stoppedEarly = $stoppedEarly || $counts[self::THROTTLED] > 0 || $counts[self::FAILED] > 0;

        $this->logger->info('Campaign send loop finished', [
            'campaign_id' => $campaign->getId(),
            'total_recipients' => $total,
            'send_attempted' => $counts[self::SENT] + $counts[self::FAILED],
            'skipped_already_processed' => $counts[self::SKIPPED],
            'throttled' => $counts[self::THROTTLED],
            'invalid_emails' => $counts[self::INVALID],
            'failed_sends' => $counts[self::FAILED],
            'stopped_early' => $stoppedEarly,
        ]);

        return $stoppedEarly;
    }

    /**
     * @return string one of the outcome constants
     * @throws MessageCacheMissingException
     */
    private function processSubscriber(Message $campaign, Subscriber $subscriber, string $cacheKey, int $index): string
    {
        $existing = $this->userMessageRepository->findByUserAndMessage($subscriber, $campaign);
        if ($existing && $existing->getStatus() !== UserMessageStatus::Todo) {
            $this->logger->debug('Skipping subscriber: already processed', [
                'campaign_id' => $campaign->getId(),
                'subscriber_id' => $subscriber->getId(),
                'existing_status' => $existing->getStatus()->value,
            ]);

            return self::SKIPPED;
        }

        if (!$this->domainRateLimiter->attemptSend($subscriber->getEmail())->allowed) {
            // Leave no UserMessage record so this subscriber is picked up again on a
            // later run, once their domain's throttle window has passed.
            $this->logger->debug('Skipping subscriber: domain rate limit hit', [
                'campaign_id' => $campaign->getId(),
                'subscriber_id' => $subscriber->getId(),
                'email_domain' => substr((string) strrchr($subscriber->getEmail(), '@'), 1),
            ]);

            return self::THROTTLED;
        }

        $messagePrecacheDto = $this->cache->get($cacheKey);
        if (!$messagePrecacheDto instanceof MessagePrecacheDto) {
            $this->logger->error('Message precache missing, aborting loop', [
                'campaign_id' => $campaign->getId(),
                'cache_key' => $cacheKey,
                'processed' => $index,
            ]);
            throw new MessageCacheMissingException();
        }

        $userMessage = $existing ?? new UserMessage($subscriber, $campaign);
        $userMessage->setStatus(UserMessageStatus::Active);
        $this->userMessageRepository->save($userMessage);

        if (!filter_var($subscriber->getEmail(), FILTER_VALIDATE_EMAIL)) {
            $this->logger->warning('Invalid email address, skipping send', [
                'campaign_id' => $campaign->getId(),
                'subscriber_id' => $subscriber->getId(),
            ]);
            $this->emailSender->handleInvalidEmail($userMessage, $subscriber, $campaign);
            $this->release($subscriber, $userMessage);

            return self::INVALID;
        }

        $this->logger->debug('Sending to subscriber', [
            'campaign_id' => $campaign->getId(),
            'subscriber_id' => $subscriber->getId(),
        ]);
        $sent = $this->emailSender->send($campaign, $subscriber, $userMessage, $messagePrecacheDto);
        $this->release($subscriber, $userMessage);

        return $sent ? self::SENT : self::FAILED;
    }

    /**
     * Stops the entity manager tracking a recipient once it has been handled. Otherwise every subscriber and
     * UserMessage stays in the identity map and unit of work until the campaign finishes, so memory grows
     * linearly with the recipient count and a large campaign exhausts the PHP memory limit.
     */
    private function release(object ...$entities): void
    {
        foreach ($entities as $entity) {
            $this->entityManager->detach($entity);
        }
    }

    /**
     * Loads the recipients a batch at a time. Yields each subscriber under its position in $subscriberIds, so the
     * progress logged by the caller is unchanged;
     * ids that no longer resolve (subscriber deleted meanwhile) are skipped
     *
     * @param int[] $subscriberIds
     * @return Generator<int, Subscriber>
     */
    private function subscribersInBatches(array $subscriberIds): Generator
    {
        $offset = 0;
        foreach (array_chunk($subscriberIds, self::BATCH_SIZE) as $batchIds) {
            $this->linkTrackService->flushBufferedTotals();
            $subscribers = $this->subscriberRepository->findByIds($batchIds);
            foreach ($batchIds as $position => $id) {
                if (isset($subscribers[$id])) {
                    yield $offset + $position => $subscribers[$id];
                }
            }
            $offset += count($batchIds);
        }
    }
}
