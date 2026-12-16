<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Command;

use Doctrine\ORM\EntityManagerInterface;
use Exception;
use PhpList\Core\Domain\Messaging\Service\ConsecutiveBounceHandler;
use PhpList\Core\Domain\Messaging\Service\LockService;
use PhpList\Core\Domain\Messaging\Service\Processor\AdvancedBounceRulesProcessor;
use PhpList\Core\Domain\Messaging\Service\Processor\BounceProtocolProcessor;
use PhpList\Core\Domain\Messaging\Service\Processor\UnidentifiedBounceReprocessor;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

#[AsCommand(name: 'phplist:bounces:process', description: 'Process bounce mailbox')]
class ProcessBouncesCommand extends Command
{
    protected function configure(): void
    {
        $this
            ->addOption('protocol', null, InputOption::VALUE_REQUIRED, 'Mailbox protocol: pop or mbox', 'pop')
            ->addOption(
                'purge-unprocessed',
                null,
                InputOption::VALUE_NONE,
                'Delete/remove unprocessed messages from mailbox'
            )
            ->addOption(
                'mailbox',
                null,
                InputOption::VALUE_REQUIRED,
                'Mbox file path (defaults to BOUNCE_IMAP_MAILBOX)',
                '',
            )
            ->addOption(
                'maximum',
                null,
                InputOption::VALUE_REQUIRED,
                'Maximum number of bounces to process per mailbox in a run',
                '100000',
            )
            ->addOption('rules-batch-size', null, InputOption::VALUE_OPTIONAL, 'Advanced rules batch size', '1000')
            ->addOption('test', 't', InputOption::VALUE_NONE, 'Test mode: do not delete from mailbox')
            ->addOption('force', 'f', InputOption::VALUE_NONE, 'Force run: kill other processes if locked');
    }

    public function __construct(
        private readonly LockService $lockService,
        private readonly LoggerInterface $logger,
        /** @var iterable<BounceProtocolProcessor> */
        private readonly iterable $protocolProcessors,
        private readonly AdvancedBounceRulesProcessor $advancedRulesProcessor,
        private readonly UnidentifiedBounceReprocessor $unidentifiedReprocessor,
        private readonly ConsecutiveBounceHandler $consecutiveBounceHandler,
        private readonly TranslatorInterface $translator,
        private readonly EntityManagerInterface $entityManager,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $inputOutput = new SymfonyStyle($input, $output);

        if (!function_exists('imap_open')) {
            $inputOutput->note($this->translator->trans(
                'PHP IMAP extension not available. Falling back to Webklex IMAP.'
            ));
        }

        $force = (bool)$input->getOption('force');
        $sendProcess = $this->lockService->acquirePageLock('processbounces', $force);
        $this->entityManager->flush();
        $lock = $sendProcess?->getId();

        if (($lock ?? 0) === 0) {
            $forceLockFailed = $this->translator->trans('Could not apply force lock. Aborting.');
            $lockFailed = $this->translator->trans('Another bounce processing is already running. Aborting.');

            $inputOutput->warning($force ? $forceLockFailed : $lockFailed);

            return $force ? Command::FAILURE : Command::SUCCESS;
        }

        try {
            $inputOutput->title($this->translator->trans('Processing bounces'));
            $protocol = (string)$input->getOption('protocol');

            $processor = $this->findProcessorFor($protocol);
            if ($processor === null) {
                $inputOutput->error(
                    $this->translator->trans('Unsupported protocol: %protocol%', ['%protocol%' => $protocol])
                );

                return Command::FAILURE;
            }

            $downloadReport = $this->runPhases($processor, $input, $inputOutput, $lock);
            if ($downloadReport === null) {
                return Command::FAILURE;
            }

            $this->logger->info('Bounce processing completed', ['downloadReport' => $downloadReport]);
            $inputOutput->success($this->translator->trans('Bounce processing completed.'));

            return Command::SUCCESS;
        } catch (Exception $e) {
            $this->logger->error('Bounce processing failed', ['exception' => $e]);
            $inputOutput->error($this->translator->trans('Error: %message%', ['%message%' => $e->getMessage()]));

            return Command::FAILURE;
        } finally {
            $this->lockService->release($lock);
        }
    }

    /**
     * Runs the processing phases, renewing the lock after each of them. Returns the download report, or null when
     * the lock was lost and processing was stopped.
     */
    private function runPhases(
        BounceProtocolProcessor $processor,
        InputInterface $input,
        SymfonyStyle $inputOutput,
        int $lock,
    ): ?string {
        $downloadReport = '';
        $phases = [
            function () use ($processor, $input, $inputOutput, &$downloadReport): void {
                $downloadReport .= $processor->process($input, $inputOutput);
            },
            fn() => $this->unidentifiedReprocessor->process($inputOutput),
            fn() => $this->advancedRulesProcessor->process(
                $inputOutput,
                (int)$input->getOption('rules-batch-size')
            ),
        ];

        foreach ($phases as $phase) {
            $phase();
            if (!$this->renewLock($lock, $inputOutput)) {
                return null;
            }
        }

        $this->consecutiveBounceHandler->handle($inputOutput);
        // the handler only schedules the history entries (also of the last subscriber it processed)
        $this->entityManager->flush();

        return $downloadReport;
    }

    /**
     * Refreshes the lock's stale-detection timestamp between phases so a healthy run is not taken over by another
     * process. Returns false when the lock was lost (killed by --force or declared stale), so processing must stop.
     * A lost lock is checked before renewing, because renewing would revive a dead lock row.
     */
    private function renewLock(int $lock, SymfonyStyle $inputOutput): bool
    {
        if ($this->lockService->checkLock($lock) <= 0) {
            $message = 'Bounce processing lock was lost to another process. Aborting.';
            $this->logger->warning($message);
            $inputOutput->error($this->translator->trans($message));

            return false;
        }

        $this->lockService->keepLock($lock);

        return true;
    }

    private function findProcessorFor(string $protocol): ?BounceProtocolProcessor
    {
        foreach ($this->protocolProcessors as $processor) {
            if ($processor->getProtocol() === $protocol) {
                return $processor;
            }
        }

        return null;
    }
}
