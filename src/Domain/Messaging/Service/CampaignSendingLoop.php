<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use Doctrine\ORM\EntityManagerInterface;
use Generator;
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
 */
class CampaignSendingLoop
{
    private const BATCH_SIZE = 200;

    public function __construct(
        private readonly UserMessageRepository $userMessageRepository,
        private readonly MaxProcessTimeLimiter $timeLimiter,
        private readonly DomainRateLimiter $domainRateLimiter,
        private readonly CacheInterface $cache,
        private readonly CampaignEmailSender $emailSender,
        private readonly LoggerInterface $logger,
        private readonly EntityManagerInterface $entityManager,
        private readonly SubscriberRepository $subscriberRepository,
    ) {
    }

    /**
     * @param int[] $subscriberIds recipients, hydrated in batches so memory does not grow with the campaign size
     * @return bool whether processing stopped before exhausting the recipients (time limit or domain throttle hit)
     * @throws MessageCacheMissingException if the precached message content has expired from cache
     */
    public function run(Message $campaign, array $subscriberIds, string $cacheKey): bool
    {
        $this->timeLimiter->start();
        $stoppedEarly = false;

        $total = count($subscriberIds);
        $sentAttempted = 0;
        $skippedAlreadyProcessed = 0;
        $throttled = 0;
        $invalidEmails = 0;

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

            $existing = $this->userMessageRepository->findByUserAndMessage($subscriber, $campaign);
            if ($existing && $existing->getStatus() !== UserMessageStatus::Todo) {
                $skippedAlreadyProcessed++;
                $this->logger->debug('Skipping subscriber: already processed', [
                    'campaign_id' => $campaign->getId(),
                    'subscriber_id' => $subscriber->getId(),
                    'existing_status' => $existing->getStatus()->value,
                ]);
                continue;
            }

            if (!$this->domainRateLimiter->attemptSend($subscriber->getEmail())->allowed) {
                // Leave no UserMessage record so this subscriber is picked up again on a
                // later run, once their domain's throttle window has passed.
                $stoppedEarly = true;
                $throttled++;
                $this->logger->debug('Skipping subscriber: domain rate limit hit', [
                    'campaign_id' => $campaign->getId(),
                    'subscriber_id' => $subscriber->getId(),
                    'email_domain' => substr((string) strrchr($subscriber->getEmail(), '@'), 1),
                ]);
                continue;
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
                $invalidEmails++;
                $this->logger->warning('Invalid email address, skipping send', [
                    'campaign_id' => $campaign->getId(),
                    'subscriber_id' => $subscriber->getId(),
                ]);
                $this->emailSender->handleInvalidEmail($userMessage, $subscriber, $campaign);
                $this->release($subscriber, $userMessage);
                continue;
            }

            $sentAttempted++;
            $this->logger->debug('Sending to subscriber', [
                'campaign_id' => $campaign->getId(),
                'subscriber_id' => $subscriber->getId(),
            ]);
            $this->emailSender->send($campaign, $subscriber, $userMessage, $messagePrecacheDto);
            $this->release($subscriber, $userMessage);
        }

        $this->logger->info('Campaign send loop finished', [
            'campaign_id' => $campaign->getId(),
            'total_recipients' => $total,
            'send_attempted' => $sentAttempted,
            'skipped_already_processed' => $skippedAlreadyProcessed,
            'throttled' => $throttled,
            'invalid_emails' => $invalidEmails,
            'stopped_early' => $stoppedEarly,
        ]);

        return $stoppedEarly;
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
     * progress logged by the caller is unchanged; ids that no longer resolve (subscriber deleted meanwhile) are skipped.
     *
     * @param int[] $subscriberIds
     * @return Generator<int, Subscriber>
     */
    private function subscribersInBatches(array $subscriberIds): Generator
    {
        $offset = 0;
        foreach (array_chunk($subscriberIds, self::BATCH_SIZE) as $batchIds) {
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
