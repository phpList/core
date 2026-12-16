<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Messaging\Service\SubscriberBlacklistService;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Model\UserBlacklist;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberBlacklistManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberHistoryManager;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\Translator;

class SubscriberBlacklistServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $entityManager;
    private SubscriberBlacklistManager&MockObject $blacklistManager;
    private SubscriberHistoryManager&MockObject $historyManager;
    private RequestStack $requestStack;
    private SubscriberBlacklistService $subject;

    protected function setUp(): void
    {
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->blacklistManager = $this->createMock(SubscriberBlacklistManager::class);
        $this->historyManager = $this->createMock(SubscriberHistoryManager::class);
        $this->requestStack = new RequestStack();

        $this->subject = new SubscriberBlacklistService(
            $this->entityManager,
            $this->blacklistManager,
            $this->historyManager,
            $this->requestStack,
            new Translator('en'),
        );
    }

    public function testBlacklistWithoutRequestStillWritesHistoryAndSetsFlag(): void
    {
        $subscriber = new Subscriber('bounced@example.test');
        $entry = new UserBlacklist('bounced@example.test');

        $this->blacklistManager->expects($this->once())
            ->method('addEmailToBlacklist')
            ->with('bounced@example.test', '5 consecutive bounces, threshold reached')
            ->willReturn($entry);
        $this->blacklistManager->expects($this->never())->method('addBlacklistData');
        $this->historyManager->expects($this->once())
            ->method('addHistory')
            ->with($subscriber, 'Added to blacklist', $this->stringContains('5 consecutive bounces'));

        // no request on the stack: this is how bounce processing and commands run
        $this->subject->blacklist($subscriber, '5 consecutive bounces, threshold reached');

        $this->assertTrue($subscriber->isBlacklisted());
    }

    public function testBlacklistRecordsRequestAddressWhenThereIsARequest(): void
    {
        $subscriber = new Subscriber('someone@example.test');
        $entry = new UserBlacklist('someone@example.test');
        $this->blacklistManager->method('addEmailToBlacklist')->willReturn($entry);

        $this->requestStack->push(Request::create('/', 'GET', [], [], [], ['REMOTE_ADDR' => '203.0.113.9']));

        $this->blacklistManager->expects($this->once())
            ->method('addBlacklistData')
            ->with($entry, 'REMOTE_ADDR', '203.0.113.9');
        $this->historyManager->expects($this->once())->method('addHistory');

        $this->subject->blacklist($subscriber, 'unsubscribed by hand');
    }
}
