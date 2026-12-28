<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service;

use DateTime;
use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Messaging\Model\Bounce;
use PhpList\Core\Domain\Messaging\Service\Manager\BounceManager;
use PhpList\Core\Domain\Messaging\Service\MessageParser;
use PhpList\Core\Domain\Messaging\Service\Processor\BounceDataProcessor;
use PhpList\Core\Domain\Messaging\Service\WebklexBounceProcessingService;
use PhpList\Core\Domain\Messaging\Service\WebklexImapClientFactory;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\Folder;
use Webklex\PHPIMAP\Query\WhereQuery;
use Webklex\PHPIMAP\Support\MessageCollection;

class WebklexBounceProcessingServiceTest extends TestCase
{
    public function testWritesWhatProcessingScheduledBeforeDetachingEntities(): void
    {
        $order = [];

        $query = $this->getMockBuilder(WhereQuery::class)
            ->disableOriginalConstructor()
            ->onlyMethods(['__call', 'limit', 'get'])
            ->getMock();
        $query->method('__call')->willReturnSelf();
        $query->method('limit')->willReturnSelf();
        $query->method('get')->willReturn(new MessageCollection([$this->message(), $this->message()]));

        $folder = $this->createMock(Folder::class);
        $folder->method('query')->willReturn($query);
        $client = $this->createMock(Client::class);
        $client->method('getFolder')->willReturn($folder);
        $factory = $this->createMock(WebklexImapClientFactory::class);
        $factory->method('makeForMailbox')->willReturn($client);
        $factory->method('getFolderName')->willReturn('INBOX');

        $parser = $this->createMock(MessageParser::class);
        $parser->method('decodeBody')->willReturnArgument(1);
        $bounceManager = $this->createMock(BounceManager::class);
        $bounceManager->method('create')->willReturn(new Bounce());

        // e.g. a bounced system message: the subscriber history entry is only scheduled by the processor
        $dataProcessor = $this->createMock(BounceDataProcessor::class);
        $dataProcessor->method('process')->willReturnCallback(function () use (&$order): bool {
            $order[] = 'process';

            return true;
        });

        $entityManager = $this->createMock(EntityManagerInterface::class);
        $entityManager->method('flush')->willReturnCallback(function () use (&$order): void {
            $order[] = 'flush';
        });
        $entityManager->method('clear')->willReturnCallback(function () use (&$order): void {
            $order[] = 'clear';
        });

        $service = new WebklexBounceProcessingService(
            bounceManager: $bounceManager,
            logger: new NullLogger(),
            messageParser: $parser,
            clientFactory: $factory,
            bounceDataProcessor: $dataProcessor,
            purgeProcessed: false,
            purgeUnprocessed: false,
            entityManager: $entityManager,
        );

        $service->processMailbox('{imap.example.com:993/imap/ssl}INBOX', 10, true);

        $this->assertSame(['process', 'flush', 'clear', 'process', 'flush', 'clear'], $order);
    }

    public function testRefusesLocalMboxFileWithoutTouchingTheRemoteMailbox(): void
    {
        $factory = $this->createMock(WebklexImapClientFactory::class);
        $factory->expects($this->never())->method('makeForMailbox');
        $bounceManager = $this->createMock(BounceManager::class);
        $bounceManager->expects($this->never())->method('create');

        $service = new WebklexBounceProcessingService(
            bounceManager: $bounceManager,
            logger: new NullLogger(),
            messageParser: $this->createMock(MessageParser::class),
            clientFactory: $factory,
            bounceDataProcessor: $this->createMock(BounceDataProcessor::class),
            purgeProcessed: true,
            purgeUnprocessed: true,
            entityManager: $this->createMock(EntityManagerInterface::class),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('mbox processing needs the PHP imap extension');
        $service->processMailbox('/var/spool/mail/bounces', 10, false);
    }

    private function message(): object
    {
        return new class {
            public function getHeader(): object
            {
                return new class {
                    public function toString(): string
                    {
                        return "Subject: Undelivered\r\n";
                    }
                };
            }

            public function getTextBody(): string
            {
                return 'Delivery failed';
            }

            public function getHTMLBody(): string
            {
                return '';
            }

            public function getDate(): DateTime
            {
                return new DateTime('2026-12-01 10:00:00');
            }
        };
    }
}
