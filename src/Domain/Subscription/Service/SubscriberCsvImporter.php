<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Subscription\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Identity\Model\Administrator;
use PhpList\Core\Domain\Messaging\Message\SubscriptionConfirmationMessage;
use PhpList\Core\Domain\Subscription\Exception\CouldNotReadUploadedFileException;
use PhpList\Core\Domain\Subscription\Model\Dto\ChangeSetDto;
use PhpList\Core\Domain\Subscription\Model\Dto\ImportSubscriberDto;
use PhpList\Core\Domain\Subscription\Model\Dto\SubscriberImportOptions;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use PhpList\Core\Domain\Subscription\Repository\UserBlacklistRepository;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberAttributeManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberHistoryManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriptionManager;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use Throwable;

/**
 * Handles full subscriber import workflow, including DB transactions and message dispatching.
 *
 * Note: Although this lives in the Service namespace, it acts as an *application service* —
 * it orchestrates multiple domain services and manages transactions/flushes directly.
 * This is an intentional exception for this complex import use case.
 *
 * @SuppressWarnings("CouplingBetweenObjects")
 * @SuppressWarnings("ExcessiveParameterList")
 */
class SubscriberCsvImporter
{
    public function __construct(
        private readonly SubscriberManager $subscriberManager,
        private readonly SubscriberAttributeManager $attributeManager,
        private readonly SubscriptionManager $subscriptionManager,
        private readonly SubscriberRepository $subscriberRepository,
        private readonly CsvToDtoImporter $csvToDtoImporter,
        private readonly EntityManagerInterface $entityManager,
        private readonly TranslatorInterface $translator,
        private readonly MessageBusInterface $messageBus,
        private readonly SubscriberHistoryManager $subscriberHistoryManager,
        private readonly UserBlacklistRepository $blacklistRepository,
        private readonly EmailTldValidator $emailTldValidator,
    ) {
    }

    /**
     * Import subscribers from a CSV file.
     * @return array Import statistics: created, updated, skipped, blacklisted, invalid_email, failed, errors
     * @throws CouldNotReadUploadedFileException
     */
    public function importFromCsv(
        UploadedFile $file,
        SubscriberImportOptions $options,
        ?Administrator $admin = null
    ): array {
        $stats = [
            'created' => 0,
            'updated' => 0,
            'skipped' => 0,
            'blacklisted' => 0,
            'invalid_email' => 0,
            // operational failures (e.g. an unknown list, a database error), as opposed to rows skipped as bad data
            'failed' => 0,
            'errors' => [],
        ];

        try {
            $path = $file->getRealPath();
            if ($path === false) {
                throw new CouldNotReadUploadedFileException(
                    $this->translator->trans('Could not read the uploaded file.')
                );
            }

            $result = $this->csvToDtoImporter->parseAndValidate($path);

            foreach ($result['valid'] as $dto) {
                try {
                    $this->entityManager->beginTransaction();

                    $message = $this->processRow($dto, $options, $stats, $admin);

                    if ($options->dryRun) {
                        $this->entityManager->rollback();
                    } else {
                        $this->entityManager->flush();
                        $this->entityManager->commit();
                        if ($message !== null) {
                            $this->messageBus->dispatch($message);
                        }
                    }
                } catch (Throwable $e) {
                    $this->entityManager->rollback();

                    $stats['errors'][] = $this->translator->trans(
                        'Error processing %email%: %error%',
                        ['%email%' => $dto->email, '%error%' => $e->getMessage()]
                    );
                    $stats['skipped']++;
                    $stats['failed']++;
                }
            }

            foreach ($result['errors'] as $line => $messages) {
                $stats['errors'][] = 'Line ' . $line . ': ' . implode('; ', $messages);
                $stats['skipped']++;
            }
        } catch (Throwable $e) {
            $stats['errors'][] = $this->translator->trans(
                'General import error: %error%',
                ['%error%' => $e->getMessage()]
            );
            $stats['failed']++;
        }

        return $stats;
    }

    /**
     * Import subscribers with an update strategy.
     * @param UploadedFile $file The uploaded CSV file
     * @return array Import statistics
     */
    public function importAndUpdateFromCsv(
        UploadedFile $file,
        Administrator $admin,
        ?array $listIds = [],
        bool $dryRun = false
    ): array {
        return $this->importFromCsv(
            file: $file,
            options: new SubscriberImportOptions(updateExisting: true, listIds: $listIds, dryRun: $dryRun),
            admin: $admin,
        );
    }

    /**
     * Import subscribers without updating existing ones.
     * @param UploadedFile $file The uploaded CSV file
     * @return array Import statistics
     */
    public function importNewFromCsv(
        UploadedFile $file,
        Administrator $admin,
        ?array $listIds = [],
        bool $dryRun = false
    ): array {
        return $this->importFromCsv(
            file: $file,
            options: new SubscriberImportOptions(listIds: $listIds, dryRun: $dryRun),
            admin: $admin,
        );
    }

    /**
     * Process a single row from the CSV file.
     */
    private function processRow(
        ImportSubscriberDto $dto,
        SubscriberImportOptions $options,
        array &$stats,
        ?Administrator $admin = null
    ): ?SubscriptionConfirmationMessage {
        if ($this->handleInvalidEmail($dto, $options, $stats)) {
            return null;
        }

        [$subscriber, $conflictError] = $this->resolveSubscriber($dto);

        if ($conflictError !== null) {
            $stats['skipped']++;
            $stats['errors'][] = $conflictError;
            return null;
        }

        if ($this->handleSkipCase($subscriber, $options, $stats)) {
            return null;
        }

        if ($subscriber) {
            $changeSet = $this->subscriberManager->updateFromImport($subscriber, $dto);
            $stats['updated']++;
        } else {
            $subscriber = $this->subscriberManager->createFromImport($dto);
            $stats['created']++;
        }

        $this->attributeManager->processAttributes($subscriber, $dto->extraAttributes);

        // as in phplist3, the CSV blacklisted column is ignored; only the blacklist table decides, and the flag is
        // only ever raised, never cleared, by an import
        $isBlacklisted = $this->blacklistRepository->isEmailBlacklisted($subscriber->getEmail());
        if ($isBlacklisted) {
            $subscriber->setBlacklisted(true);
            $stats['blacklisted']++;
        }

        [$listLines, $addedNewSubscriberToList] = $this->getHistoryListLines($subscriber, $options, $isBlacklisted);

        $this->subscriberHistoryManager->addHistoryFromImport(
            subscriber: $subscriber,
            listLines: $listLines,
            changeSetDto: $changeSet ?? new ChangeSetDto(),
            admin: $admin
        );

        return $this->prepareConfirmationMessage($subscriber, $options, $dto, $addedNewSubscriberToList);
    }

    private function resolveSubscriber(ImportSubscriberDto $dto): array
    {
        $byEmail = $this->subscriberRepository->findOneByEmail($dto->email);
        $byFk = null;

        if ($dto->foreignKey !== null) {
            $byFk = $this->subscriberRepository->findOneByForeignKey($dto->foreignKey);
        }

        if ($byEmail && $byFk && $byEmail->getId() !== $byFk->getId()) {
            return [null, $this->translator->trans('Conflict: email and foreign key refer to different subscribers.')];
        }

        return [$byFk ?? $byEmail, null];
    }

    private function handleInvalidEmail(
        ImportSubscriberDto $dto,
        SubscriberImportOptions $options,
        array &$stats
    ): bool {
        if (!filter_var($dto->email, FILTER_VALIDATE_EMAIL) || !$this->emailTldValidator->hasKnownTld($dto->email)) {
            if ($options->skipInvalidEmail) {
                $stats['skipped']++;
                $stats['invalid_email']++;
                $stats['errors'][] = $this->translator->trans('Invalid email: %email%', ['%email%' => $dto->email]);

                return true;
            }

            $dto->email = 'invalid_' . $dto->email;
            $dto->sendConfirmation = false;
        }

        return false;
    }

    private function handleSkipCase(
        ?Subscriber $existingSubscriber,
        SubscriberImportOptions $options,
        array &$stats
    ): bool {
        if ($existingSubscriber && !$options->updateExisting) {
            $stats['skipped']++;

            return true;
        }

        return false;
    }

    private function prepareConfirmationMessage(
        Subscriber $subscriber,
        SubscriberImportOptions $options,
        ImportSubscriberDto $dto,
        bool $addedNewSubscriberToList
    ): ?SubscriptionConfirmationMessage {
        if ($options->notify && $dto->sendConfirmation && $addedNewSubscriberToList) {
            return new SubscriptionConfirmationMessage(
                email: $subscriber->getEmail(),
                uniqueId: $subscriber->getUniqueId(),
                listIds: $options->listIds,
                htmlEmail: $subscriber->hasHtmlEmail(),
            );
        }

        return null;
    }

    private function getHistoryListLines(
        Subscriber $subscriber,
        SubscriberImportOptions $options,
        bool $isBlacklisted,
    ): array {
        $addedNewSubscriberToList = false;
        $listLines = [];
        if (!$isBlacklisted && count($options->listIds) > 0) {
            foreach ($options->listIds as $listId) {
                $created = $this->subscriptionManager->addSubscriberToAList($subscriber, $listId);
                if ($created) {
                    $addedNewSubscriberToList = true;
                    $listLines[] = $this->translator->trans(
                        'Subscribed to %list%',
                        ['%list%' => $created->getSubscriberList()->getName()]
                    );
                }
            }
        }

        return [
            $listLines,
            $addedNewSubscriberToList,
        ];
    }
}
