<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Subscription\Service\Provider;

use PhpList\Core\Domain\Messaging\Message\CampaignProcessor\CampaignProcessorMessage;
use PhpList\Core\Domain\Messaging\Message\CampaignProcessor\CampaignProcessorMessageInterface;
use PhpList\Core\Domain\Messaging\Model\Message;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberListRepository;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use PhpList\Core\Domain\Subscription\Service\Provider\SubscriberProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class SubscriberProviderTest extends TestCase
{
    private SubscriberRepository&MockObject $subscriberRepository;
    private SubscriberListRepository&MockObject $subscriberListRepository;
    private SubscriberProvider $subscriberProvider;

    protected function setUp(): void
    {
        $this->subscriberRepository = $this->createMock(SubscriberRepository::class);
        $this->subscriberListRepository = $this->createMock(SubscriberListRepository::class);

        $this->subscriberProvider = new SubscriberProvider(
            subscriberRepository: $this->subscriberRepository,
            subscriberListRepository: $this->subscriberListRepository,
        );
    }

    public function testGetSubscribersForMessageWithNoListsReturnsEmptyArray(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(123);
        $this->subscriberListRepository->method('getListsByMessage')->willReturn([]);

        $this->subscriberRepository
            ->expects($this->never())
            ->method('getSendableSubscribersBySubscribedListId');

        $result = $this->subscriberProvider->getSubscribersForMessageOrLists(
            $this->createMock(CampaignProcessorMessageInterface::class),
            $message,
        );

        $this->assertEmpty($result);
    }

    public function testGetSubscribersForMessageWithOneListButNoSubscribersReturnsEmptyArray(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(123);

        $this->subscriberListRepository
            ->method('getListIdsByMessage')
            ->willReturn([456]);

        $this->subscriberRepository
            ->expects($this->once())
            ->method('getSendableSubscribersBySubscribedListId')
            ->with(456)
            ->willReturn([]);

        $result = $this->subscriberProvider->getSubscribersForMessageOrLists(
            $this->createMock(CampaignProcessorMessageInterface::class),
            $message,
        );
        $this->assertEmpty($result);
    }

    public function testGetSubscribersForMessageWithOneListAndSubscribersReturnsSubscribers(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(123);

        $this->subscriberListRepository
            ->method('getListIdsByMessage')
            ->willReturn([456]);

        $subscriber1 = $this->createMock(Subscriber::class);
        $subscriber1->method('getEmail')->willReturn('test1@example.am');
        $subscriber2 = $this->createMock(Subscriber::class);
        $subscriber2->method('getEmail')->willReturn('test2@exsmple.am');

        $this->subscriberRepository
            ->expects($this->once())
            ->method('getSendableSubscribersBySubscribedListId')
            ->with(456)
            ->willReturn([$subscriber1, $subscriber2]);

        $result = $this->subscriberProvider->getSubscribersForMessageOrLists(
            new CampaignProcessorMessage(1),
            $message,
        );
        $this->assertCount(2, $result);
        $this->assertSame($subscriber1, $result[0]);
        $this->assertSame($subscriber2, $result[1]);
    }

    public function testGetSubscribersForMessageWithMultipleListsReturnsUniqueSubscribers(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(123);

        $this->subscriberListRepository
            ->method('getListIdsByMessage')
            ->willReturn([456, 789]);

        $subscriber1 = $this->createMock(Subscriber::class);
        $subscriber1->method('getEmail')->willReturn('test1@example.am');
        $subscriber2 = $this->createMock(Subscriber::class);
        $subscriber2->method('getEmail')->willReturn('test2@example.am');
        $subscriber3 = $this->createMock(Subscriber::class);
        $subscriber3->method('getEmail')->willReturn('test3@example.am');

        $this->subscriberRepository
            ->expects($this->exactly(2))
            ->method('getSendableSubscribersBySubscribedListId')
            ->willReturnMap([
                [456, [$subscriber1, $subscriber2]],
                [789, [$subscriber2, $subscriber3]],
            ]);

        $result = $this->subscriberProvider->getSubscribersForMessageOrLists(
            $this->createMock(CampaignProcessorMessageInterface::class),
            $message,
        );
        $this->assertCount(3, $result);

        $this->assertContains($subscriber1, $result);
        $this->assertContains($subscriber2, $result);
        $this->assertContains($subscriber3, $result);
    }

    public function testGetSubscribersForMessageExcludesSubscribersOnExcludeLists(): void
    {
        $message = $this->createMock(Message::class);
        $message->method('getId')->willReturn(123);

        $this->subscriberListRepository
            ->method('getListIdsByMessage')
            ->willReturn([456]);

        $subscriber1 = $this->createMock(Subscriber::class);
        $subscriber1->method('getEmail')->willReturn('keep@example.am');
        $subscriber2 = $this->createMock(Subscriber::class);
        $subscriber2->method('getEmail')->willReturn('exclude@example.am');

        $this->subscriberRepository
            ->method('getSendableSubscribersBySubscribedListId')
            ->with(456)
            ->willReturn([$subscriber1, $subscriber2]);

        $this->subscriberRepository
            ->expects($this->once())
            ->method('getSubscribersBySubscribedListIds')
            ->with([789])
            ->willReturn([$subscriber2]);

        $result = $this->subscriberProvider->getSubscribersForMessageOrLists(
            $this->createMock(CampaignProcessorMessageInterface::class),
            $message,
            [789],
        );

        $this->assertCount(1, $result);
        $this->assertSame($subscriber1, $result[0]);
    }

    public function testGetSubscriberIdsForMessageOrListsDeduplicatesByEmailAndAppliesExcludeLists(): void
    {
        $message = $this->createMock(Message::class);
        $data = $this->createMock(CampaignProcessorMessageInterface::class);
        $data->method('getListIds')->willReturn([1, 2]);

        $this->subscriberRepository
            ->method('getSendableSubscriberIdentitiesBySubscribedListId')
            ->willReturnMap([
                [1, [['id' => 10, 'email' => 'a@example.com'], ['id' => 11, 'email' => 'b@example.com']]],
                [2, [['id' => 10, 'email' => 'a@example.com'], ['id' => 12, 'email' => 'c@example.com']]],
            ]);
        $this->subscriberRepository
            ->expects($this->once())
            ->method('getEmailsBySubscribedListIds')
            ->with([9])
            ->willReturn(['b@example.com']);
        $this->subscriberRepository->expects($this->never())->method('getSendableSubscribersBySubscribedListId');

        $ids = $this->subscriberProvider->getSubscriberIdsForMessageOrLists($data, $message, [9]);

        $this->assertSame([10, 12], $ids);
    }

    public function testGetSubscriberIdsForMessageOrListsUsesTheCampaignListsWhenTheMessageHasNone(): void
    {
        $message = $this->createMock(Message::class);
        $data = $this->createMock(CampaignProcessorMessageInterface::class);
        $data->method('getListIds')->willReturn([]);
        $this->subscriberListRepository->method('getListIdsByMessage')->with($message)->willReturn([5]);

        $this->subscriberRepository
            ->method('getSendableSubscriberIdentitiesBySubscribedListId')
            ->with(5)
            ->willReturn([['id' => 20, 'email' => 'x@example.com']]);

        $this->assertSame([20], $this->subscriberProvider->getSubscriberIdsForMessageOrLists($data, $message));
    }
}
