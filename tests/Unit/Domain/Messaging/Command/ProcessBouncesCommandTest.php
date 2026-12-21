<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Command;

use Doctrine\ORM\EntityManagerInterface;
use Exception;
use PhpList\Core\Domain\Messaging\Command\ProcessBouncesCommand;
use PhpList\Core\Domain\Messaging\Service\ConsecutiveBounceHandler;
use PhpList\Core\Domain\Messaging\Model\SendProcess;
use PhpList\Core\Domain\Messaging\Service\LockService;
use PhpList\Core\Domain\Messaging\Service\Processor\AdvancedBounceRulesProcessor;
use PhpList\Core\Domain\Messaging\Service\Processor\BounceProtocolProcessor;
use PhpList\Core\Domain\Messaging\Service\Processor\UnidentifiedBounceReprocessor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Translation\Translator;
use Symfony\Contracts\Translation\TranslatorInterface;

class ProcessBouncesCommandTest extends TestCase
{
    private LockService&MockObject $lockService;
    private LoggerInterface&MockObject $logger;
    private BounceProtocolProcessor&MockObject $protocolProcessor;
    private AdvancedBounceRulesProcessor&MockObject $advancedRulesProcessor;
    private UnidentifiedBounceReprocessor&MockObject $unidentifiedReprocessor;
    private ConsecutiveBounceHandler&MockObject $consecutiveBounceHandler;

    private CommandTester $commandTester;
    private TranslatorInterface|MockObject $translator;
    private EntityManagerInterface|MockObject $entityManager;

    private int $lockAlive = 1;

    protected function setUp(): void
    {
        $this->lockService = $this->createMock(LockService::class);
        $this->lockAlive = 1;
        $this->lockService->method('keepLock')->willReturnCallback(fn(): bool => $this->lockAlive > 0);
        $this->logger = $this->createMock(LoggerInterface::class);
        $this->protocolProcessor = $this->createMock(BounceProtocolProcessor::class);
        $this->advancedRulesProcessor = $this->createMock(AdvancedBounceRulesProcessor::class);
        $this->unidentifiedReprocessor = $this->createMock(UnidentifiedBounceReprocessor::class);
        $this->consecutiveBounceHandler = $this->createMock(ConsecutiveBounceHandler::class);
        $this->translator = new Translator('en');
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $command = new ProcessBouncesCommand(
            lockService: $this->lockService,
            logger: $this->logger,
            protocolProcessors: [$this->protocolProcessor],
            advancedRulesProcessor: $this->advancedRulesProcessor,
            unidentifiedReprocessor: $this->unidentifiedReprocessor,
            consecutiveBounceHandler: $this->consecutiveBounceHandler,
            translator: $this->translator,
            entityManager: $this->entityManager,
        );

        $this->commandTester = new CommandTester($command);
    }

    public function testLostLockInsideAPhaseStopsProcessing(): void
    {
        $command = new ProcessBouncesCommand(
            lockService: $this->lockService,
            logger: $this->logger,
            protocolProcessors: [$this->protocolProcessor],
            advancedRulesProcessor: $this->advancedRulesProcessor,
            unidentifiedReprocessor: $this->unidentifiedReprocessor,
            consecutiveBounceHandler: $this->consecutiveBounceHandler,
            translator: $this->translator,
            entityManager: $this->entityManager,
            lockRenewInterval: 0,
        );
        $tester = new CommandTester($command);

        $this->lockService->method('acquirePageLock')->willReturn($this->sendProcess(5));
        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->method('process')->willReturn('');
        // the first row of the reprocessor renews the lock, then another process takes it over
        $this->unidentifiedReprocessor->expects($this->once())->method('process')
            ->willReturnCallback(function ($io, callable $heartbeat): void {
                $heartbeat();
                $this->lockAlive = 0;
                $heartbeat();
                $this->fail('heartbeat must throw once the lock is lost');
            });
        $events = [];
        $this->lockService->expects($this->exactly(3))->method('keepLock')->with(5)
            ->willReturnCallback(function () use (&$events): bool {
                $events[] = $this->lockAlive > 0 ? 'renewed' : 'lost';

                return $this->lockAlive > 0;
            });
        $this->entityManager->method('flush')->willReturnCallback(function () use (&$events): void {
            $events[] = 'flush';
        });
        $this->advancedRulesProcessor->expects($this->never())->method('process');
        $this->consecutiveBounceHandler->expects($this->never())->method('handle');
        $this->lockService->expects($this->once())->method('release')->with(5);

        $tester->execute([]);

        $this->assertStringContainsString('lock was lost', $tester->getDisplay());
        $this->assertSame(1, $tester->getStatusCode());
        // what earlier rows scheduled is written before processing stops
        $this->assertSame(['lost', 'flush'], array_slice($events, -2));
    }

    public function testHeartbeatIsPassedToLongRunningLoops(): void
    {
        $this->lockService->method('acquirePageLock')->willReturn($this->sendProcess(5));
        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->method('process')->willReturn('');
        $this->unidentifiedReprocessor->expects($this->once())->method('process')
            ->with($this->anything(), $this->isType('callable'));
        $this->advancedRulesProcessor->expects($this->once())->method('process')
            ->with($this->anything(), $this->anything(), $this->isType('callable'));
        $this->consecutiveBounceHandler->expects($this->once())->method('handle')
            ->with($this->anything(), $this->isType('callable'));

        $this->commandTester->execute([]);

        $this->assertSame(0, $this->commandTester->getStatusCode());
    }

    private function sendProcess(int $id): SendProcess
    {
        return $this->createConfiguredMock(SendProcess::class, ['getId' => $id]);
    }

    public function testExecuteWhenLockNotAcquired(): void
    {
        $this->lockService->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn(null);

        $this->protocolProcessor->expects($this->never())->method('getProtocol');
        $this->protocolProcessor->expects($this->never())->method('process');
        $this->unidentifiedReprocessor->expects($this->never())->method('process');
        $this->advancedRulesProcessor->expects($this->never())->method('process');
        $this->consecutiveBounceHandler->expects($this->never())->method('handle');

        $this->commandTester->execute([]);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Another bounce processing is already running. Aborting.', $output);
        $this->assertSame(0, $this->commandTester->getStatusCode());
    }

    public function testProcessingStopsWhenLockIsLost(): void
    {
        $this->lockAlive = 0;
        $this->lockService->method('acquirePageLock')->willReturn($this->sendProcess(123));
        $this->lockService->expects($this->once())->method('release')->with(123);
        $this->lockService->expects($this->once())->method('keepLock')->with(123)->willReturn(false);

        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->method('process')->willReturn('');
        $this->unidentifiedReprocessor->expects($this->never())->method('process');
        $this->consecutiveBounceHandler->expects($this->never())->method('handle');

        $this->commandTester->execute([]);

        $this->assertStringContainsString('lock was lost', $this->commandTester->getDisplay());
        $this->assertSame(1, $this->commandTester->getStatusCode());
    }

    public function testExecuteWithUnsupportedProtocol(): void
    {
        $this->lockService
            ->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn($this->sendProcess(123));
        $this->lockService
            ->expects($this->once())
            ->method('release')
            ->with(123);

        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->expects($this->never())->method('process');

        $this->commandTester->execute([
            '--protocol' => 'mbox',
        ]);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Unsupported protocol: mbox', $output);
        $this->assertSame(1, $this->commandTester->getStatusCode());
    }

    public function testSuccessfulProcessingFlow(): void
    {
        $this->lockService
            ->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn($this->sendProcess(456));
        $this->lockService
            ->expects($this->once())
            ->method('release')
            ->with(456);

        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor
            ->expects($this->once())
            ->method('process')
            ->with(
                $this->callback(function ($input) {
                    return $input->getOption('protocol') === 'pop'
                        && $input->getOption('test') === false
                        && $input->getOption('purge-unprocessed') === false;
                }),
                $this->anything()
            )
            ->willReturn('downloaded 10 messages');

        $this->unidentifiedReprocessor
            ->expects($this->once())
            ->method('process')
            ->with($this->anything());

        $this->advancedRulesProcessor
            ->expects($this->once())
            ->method('process')
            ->with($this->anything(), 1000);

        $this->consecutiveBounceHandler
            ->expects($this->once())
            ->method('handle')
            ->with($this->anything());

        $this->logger
            ->expects($this->once())
            ->method('info')
            ->with('Bounce processing completed', $this->arrayHasKey('downloadReport'));

        $this->commandTester->execute([]);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Bounce processing completed.', $output);
        $this->assertSame(0, $this->commandTester->getStatusCode());
    }

    public function testProcessingFlowWhenProcessorThrowsException(): void
    {
        $this->lockService
            ->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn($this->sendProcess(42));
        $this->lockService
            ->expects($this->once())
            ->method('release')
            ->with(42);

        $this->protocolProcessor->method('getProtocol')->willReturn('pop');

        $this->protocolProcessor
            ->expects($this->once())
            ->method('process')
            ->willThrowException(new Exception('boom'));

        $this->unidentifiedReprocessor->expects($this->never())->method('process');
        $this->advancedRulesProcessor->expects($this->never())->method('process');
        $this->consecutiveBounceHandler->expects($this->never())->method('handle');

        $this->logger
            ->expects($this->once())
            ->method('error')
            ->with('Bounce processing failed', $this->arrayHasKey('exception'));

        $this->commandTester->execute([]);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Error: boom', $output);
        $this->assertSame(1, $this->commandTester->getStatusCode());
    }

    public function testForceOptionIsPassedToLockService(): void
    {
        $this->lockService->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', true)
            ->willReturn($this->sendProcess(1));
        $this->protocolProcessor->method('getProtocol')->willReturn('pop');

        $this->commandTester->execute([
            '--force' => true,
        ]);

        $this->assertSame(0, $this->commandTester->getStatusCode());
    }
    public function testForceLockFailureReturnsFailureAndMessage(): void
    {
        $this->lockService->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', true)
            ->willReturn(null);

        $this->protocolProcessor->expects($this->never())->method('process');
        $this->advancedRulesProcessor->expects($this->never())->method('process');
        $this->consecutiveBounceHandler->expects($this->never())->method('handle');

        $this->commandTester->execute([
            '--force' => true,
        ]);

        $output = $this->commandTester->getDisplay();
        $this->assertStringContainsString('Could not apply force lock. Aborting.', $output);
        $this->assertSame(1, $this->commandTester->getStatusCode());
    }

    public function testRulesBatchSizeOptionIsRespected(): void
    {
        $this->lockService
            ->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn($this->sendProcess(10));
        $this->lockService
            ->expects($this->once())
            ->method('release')
            ->with(10);

        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->method('process')->willReturn('');

        $this->advancedRulesProcessor
            ->expects($this->once())
            ->method('process')
            ->with($this->anything(), 50);

        $this->commandTester->execute([
            '--rules-batch-size' => 50,
        ]);

        $this->assertSame(0, $this->commandTester->getStatusCode());
    }

    public function testEntityManagerIsFlushedAfterLockAcquireAttempt(): void
    {
        $this->lockService->expects($this->once())
            ->method('acquirePageLock')
            ->with('processbounces', false)
            ->willReturn(null);

        $this->entityManager->expects($this->once())
            ->method('flush');

        $this->commandTester->execute([]);

        $this->assertSame(0, $this->commandTester->getStatusCode());
    }

    public function testEntityManagerIsFlushedAfterConsecutiveBounceHandler(): void
    {
        $order = [];
        $this->lockService->method('acquirePageLock')->willReturn($this->sendProcess(123));
        $this->protocolProcessor->method('getProtocol')->willReturn('pop');
        $this->protocolProcessor->method('process')->willReturn('');
        $this->consecutiveBounceHandler->method('handle')->willReturnCallback(function () use (&$order) {
            $order[] = 'handle';
        });
        $this->entityManager->method('flush')->willReturnCallback(function () use (&$order) {
            $order[] = 'flush';
        });

        $this->commandTester->execute([]);

        // after the lock, after each of the three phases, and after the consecutive bounce handler
        $this->assertSame(['flush', 'flush', 'flush', 'flush', 'handle', 'flush'], $order);
    }
}
