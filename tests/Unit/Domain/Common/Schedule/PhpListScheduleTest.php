<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Common\Schedule;

use PhpList\Core\Domain\Common\Schedule\PhpListSchedule;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Messenger\RunCommandMessage;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Scheduler\Generator\MessageContext;
use Symfony\Component\Scheduler\Generator\MessageGenerator;
use Symfony\Component\Scheduler\RecurringMessage;

class PhpListScheduleTest extends TestCase
{
    /** @return list<string> */
    private function commands(PhpListSchedule $provider): array
    {
        $commands = [];
        /** @var RecurringMessage $recurring */
        foreach ($provider->getSchedule()->getRecurringMessages() as $recurring) {
            $now = new \DateTimeImmutable('2026-01-01 00:00:00');
            $context = new MessageContext('default', $recurring->getId(), $recurring->getTrigger(), $now);
            foreach ($recurring->getProvider()->getMessages($context) as $message) {
                self::assertInstanceOf(RunCommandMessage::class, $message);
                $commands[] = $message->input;
            }
        }

        return $commands;
    }

    public function testDefaultScheduleContainsAllRecurringCommands(): void
    {
        $provider = new PhpListSchedule(new LockFactory(new InMemoryStore()), new ArrayAdapter());

        self::assertSame(
            [
                'phplist:process-queue',
                'phplist:bounces:process',
                'phplist:update-tlds',
                'phplist:clean-up-old-session-tokens',
            ],
            $this->commands($provider)
        );
    }

    public function testEmptyIntervalDisablesEntry(): void
    {
        $provider = new PhpListSchedule(new LockFactory(new InMemoryStore()), new ArrayAdapter(), bounceInterval: '');

        self::assertNotContains('phplist:bounces:process', $this->commands($provider));
        self::assertContains('phplist:process-queue', $this->commands($provider));
    }

    public function testDailyAndMonthlyEntriesRunAfterWorkerRestart(): void
    {
        $state = new ArrayAdapter();
        $clock = new MockClock('2026-01-01 00:00:00');

        $firstWorker = new MessageGenerator(
            new PhpListSchedule(new LockFactory(new InMemoryStore()), $state),
            'default',
            $clock
        );
        iterator_to_array($firstWorker->getMessages(), false);

        // worker restarts (new process: fresh lock store, same durable state) well after the daily
        // and monthly intervals elapsed
        $clock->modify('+32 days');
        $secondWorker = new MessageGenerator(
            new PhpListSchedule(new LockFactory(new InMemoryStore()), $state),
            'default',
            $clock
        );
        $commands = [];
        foreach ($secondWorker->getMessages() as $message) {
            $commands[] = $message->input;
        }

        self::assertContains('phplist:bounces:process', $commands);
        self::assertContains('phplist:update-tlds', $commands);
        self::assertContains('phplist:clean-up-old-session-tokens', $commands);
    }
}
