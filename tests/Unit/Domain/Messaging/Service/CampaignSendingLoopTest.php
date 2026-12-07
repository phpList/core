<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Analytics\Service\LinkTrackService;
use PhpList\Core\Domain\Messaging\Exception\MessageCacheMissingException;
use PhpList\Core\Domain\Messaging\Model\Dto\DomainThrottleResult;
use PhpList\Core\Domain\Messaging\Model\Dto\MessagePrecacheDto;
use PhpList\Core\Domain\Messaging\Model\Message;
use PhpList\Core\Domain\Messaging\Model\Message\UserMessageStatus;
use PhpList\Core\Domain\Messaging\Model\UserMessage;
use PhpList\Core\Domain\Messaging\Repository\UserMessageRepository;
use PhpList\Core\Domain\Messaging\Service\CampaignEmailSender;
use PhpList\Core\Domain\Messaging\Service\CampaignSendingLoop;
use PhpList\Core\Domain\Messaging\Service\DomainRateLimiter;
use PhpList\Core\Domain\Messaging\Service\MaxProcessTimeLimiter;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;

class CampaignSendingLoopTest extends TestCase
{
    private UserMessageRepository|MockObject $userMessageRepository;
    private MaxProcessTimeLimiter|MockObject $timeLimiter;
    private DomainRateLimiter|MockObject $domainRateLimiter;
    private CacheInterface|MockObject $cache;
    private CampaignEmailSender|MockObject $emailSender;
    private EntityManagerInterface|MockObject $entityManager;
    private SubscriberRepository|MockObject $subscriberRepository;
    private LinkTrackService|MockObject $linkTrackService;
    private CampaignSendingLoop $loop;
    private Message|MockObject $campaign;

    protected function setUp(): void
    {
        $this->userMessageRepository = $this->createMock(UserMessageRepository::class);
        $this->timeLimiter = $this->createMock(MaxProcessTimeLimiter::class);
        $this->domainRateLimiter = $this->createMock(DomainRateLimiter::class);
        $this->cache = $this->createMock(CacheInterface::class);
        $this->emailSender = $this->createMock(CampaignEmailSender::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->subscriberRepository = $this->createMock(SubscriberRepository::class);
        $this->linkTrackService = $this->createMock(LinkTrackService::class);

        $this->loop = new CampaignSendingLoop(
            $this->userMessageRepository,
            $this->timeLimiter,
            $this->domainRateLimiter,
            $this->cache,
            $this->emailSender,
            $this->createMock(LoggerInterface::class),
            $this->entityManager,
            $this->subscriberRepository,
            $this->linkTrackService,
        );

        $this->campaign = $this->createMock(Message::class);
    }

    /**
     * Makes the repository resolve the given subscribers by id, as the loop does when it loads a batch.
     *
     * @return int[] the ids to pass to the loop
     */
    private function recipientIds(Subscriber|MockObject ...$subscribers): array
    {
        $byId = [];
        foreach ($subscribers as $position => $subscriber) {
            $subscriber->method('getId')->willReturn($position + 1);
            $byId[$position + 1] = $subscriber;
        }
        $this->subscriberRepository->method('findByIds')->willReturn($byId);

        return array_keys($byId);
    }

    public function testRunReturnsFalseAndSendsToEachEligibleSubscriber(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));

        $precached = new MessagePrecacheDto();
        $this->cache->method('get')->willReturn($precached);

        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('test@example.com');

        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);

        $this->emailSender->expects($this->once())
            ->method('send')
            ->with($this->campaign, $subscriber, $this->isInstanceOf(UserMessage::class), $precached)
            ->willReturn(true);

        $stoppedEarly = $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');

        $this->assertFalse($stoppedEarly);
    }

    public function testRunStopsTrackingEachRecipientOnceItHasBeenSent(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));
        $this->cache->method('get')->willReturn(new MessagePrecacheDto());
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);

        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('test@example.com');

        $detached = [];
        $this->entityManager->expects($this->exactly(2))
            ->method('detach')
            ->willReturnCallback(function (object $entity) use (&$detached): void {
                $detached[] = $entity;
            });

        $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');

        $this->assertSame($subscriber, $detached[0]);
        $this->assertInstanceOf(UserMessage::class, $detached[1]);
    }

    public function testRunLoadsRecipientsInBatchesAndSkipsSubscribersThatNoLongerExist(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));
        $this->cache->method('get')->willReturn(new MessagePrecacheDto());
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);

        $ids = range(1, 450);
        $batches = [];
        $this->subscriberRepository->method('findByIds')
            ->willReturnCallback(function (array $batch) use (&$batches): array {
                $batches[] = count($batch);
                $subscribers = [];
                foreach ($batch as $id) {
                    if ($id === 7) {
                        // deleted since the recipient list was resolved
                        continue;
                    }
                    $subscriber = $this->createMock(Subscriber::class);
                    $subscriber->method('getId')->willReturn($id);
                    $subscriber->method('getEmail')->willReturn('s' . $id . '@example.com');
                    $subscribers[$id] = $subscriber;
                }

                return $subscribers;
            });

        $this->emailSender->expects($this->exactly(449))->method('send')->willReturn(true);

        $this->assertFalse($this->loop->run($this->campaign, $ids, 'cache-key'));
        $this->assertSame([200, 200, 50], $batches);
    }

    public function testRunReportsStoppedEarlyWhenASendFailedSoTheCampaignIsRequeued(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));
        $this->cache->method('get')->willReturn(new MessagePrecacheDto());
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);

        $ok = $this->createMock(Subscriber::class);
        $ok->method('getEmail')->willReturn('ok@example.com');
        $failing = $this->createMock(Subscriber::class);
        $failing->method('getEmail')->willReturn('failing@example.com');

        $this->emailSender->expects($this->exactly(2))
            ->method('send')
            ->willReturnOnConsecutiveCalls(true, false);

        // the failed recipient does not stop the others, but the campaign is not finished
        $this->assertTrue($this->loop->run($this->campaign, $this->recipientIds($ok, $failing), 'cache-key'));
    }

    public function testRunBuffersLinkTrackingTotalsAndFlushesThemOncePerBatchAndAtTheEnd(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));
        $this->cache->method('get')->willReturn(new MessagePrecacheDto());
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);
        $this->emailSender->method('send')->willReturn(true);
        $this->subscriberRepository->method('findByIds')->willReturn([]);

        $this->linkTrackService->expects($this->once())->method('beginBuffering');
        // one flush before each of the 3 batches (450 recipients) and the final one that also ends the buffering
        $this->linkTrackService->expects($this->exactly(3))->method('flushBufferedTotals');
        $this->linkTrackService->expects($this->once())->method('endBuffering');

        $this->loop->run($this->campaign, range(1, 450), 'cache-key');
    }

    public function testRunEndsTheBufferingEvenWhenTheRunFails(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));
        $this->cache->method('get')->willReturn(null);
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);
        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('test@example.com');

        $this->linkTrackService->expects($this->once())->method('endBuffering');
        $this->expectException(MessageCacheMissingException::class);

        $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');
    }

    public function testRunStopsEarlyWhenTimeLimitReached(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(true);

        $subscriber = $this->createMock(Subscriber::class);
        $this->emailSender->expects($this->never())->method('send');

        $stoppedEarly = $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');

        $this->assertTrue($stoppedEarly);
    }

    public function testRunStopsEarlyAndLeavesNoUserMessageWhenDomainThrottled(): void
    {
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: false, domain: 'example.com', blockedAttempts: 1));

        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('throttled@example.com');

        $this->userMessageRepository->expects($this->never())->method('save');
        $this->emailSender->expects($this->never())->method('send');

        $stoppedEarly = $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');

        $this->assertTrue($stoppedEarly);
    }

    public function testRunSkipsSubscriberWithExistingNonTodoUserMessage(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);

        $subscriber = $this->createMock(Subscriber::class);

        $existing = $this->createMock(UserMessage::class);
        $existing->method('getStatus')->willReturn(UserMessageStatus::Sent);
        $this->userMessageRepository->method('findByUserAndMessage')->willReturn($existing);

        $this->userMessageRepository->expects($this->never())->method('save');
        $this->emailSender->expects($this->never())->method('send');

        $stoppedEarly = $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');

        $this->assertFalse($stoppedEarly);
    }

    public function testRunDelegatesInvalidEmailToEmailSender(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));

        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('not-an-email');

        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);
        $this->cache->method('get')->willReturn(new MessagePrecacheDto());

        $this->emailSender->expects($this->once())
            ->method('handleInvalidEmail')
            ->with($this->isInstanceOf(UserMessage::class), $subscriber, $this->campaign);
        $this->emailSender->expects($this->never())->method('send');

        $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');
    }

    public function testRunThrowsWhenPrecachedMessageMissingFromCache(): void
    {
        $this->timeLimiter->method('shouldStop')->willReturn(false);
        $this->domainRateLimiter->method('attemptSend')
            ->willReturn(new DomainThrottleResult(allowed: true, domain: null));

        $subscriber = $this->createMock(Subscriber::class);
        $subscriber->method('getEmail')->willReturn('test@example.com');

        $this->userMessageRepository->method('findByUserAndMessage')->willReturn(null);
        $this->cache->method('get')->willReturn(null);

        $this->userMessageRepository->expects($this->never())->method('save');
        $this->emailSender->expects($this->never())->method('send');

        $this->expectException(MessageCacheMissingException::class);

        $this->loop->run($this->campaign, $this->recipientIds($subscriber), 'cache-key');
    }
}
