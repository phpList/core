<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Subscription\Service;

use Doctrine\ORM\EntityManagerInterface;
use PhpList\Core\Domain\Subscription\Exception\SubscriptionCreationException;
use PhpList\Core\Domain\Subscription\Model\Dto\ChangeSetDto;
use PhpList\Core\Domain\Subscription\Model\Dto\ImportSubscriberDto;
use PhpList\Core\Domain\Subscription\Model\Dto\SubscriberImportOptions;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Model\SubscriberAttributeDefinition;
use PhpList\Core\Domain\Subscription\Repository\SubscriberAttributeDefinitionRepository;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use PhpList\Core\Domain\Subscription\Service\CsvToDtoImporter;
use PhpList\Core\Domain\Subscription\Service\EmailTldValidator;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberAttributeManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberHistoryManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriberManager;
use PhpList\Core\Domain\Subscription\Service\Manager\SubscriptionManager;
use PhpList\Core\Domain\Subscription\Repository\UserBlacklistRepository;
use PhpList\Core\Domain\Subscription\Service\SubscriberCsvImporter;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Translation\Translator;

class SubscriberCsvImporterTest extends TestCase
{
    private SubscriberManager&MockObject $subscriberManagerMock;
    private SubscriberAttributeManager&MockObject $attributeManagerMock;
    private SubscriberRepository&MockObject $subscriberRepositoryMock;
    private CsvToDtoImporter&MockObject $csvImporterMock;
    private SubscriberAttributeDefinitionRepository&MockObject $attributeDefinitionRepositoryMock;
    private UserBlacklistRepository&MockObject $blacklistRepositoryMock;
    private SubscriptionManager&MockObject $subscriptionManagerMock;
    private MessageBusInterface&MockObject $messageBusMock;
    private EmailTldValidator&MockObject $emailTldValidatorMock;
    private SubscriberCsvImporter $subject;

    protected function setUp(): void
    {
        $this->subscriberManagerMock = $this->createMock(SubscriberManager::class);
        $this->attributeManagerMock = $this->createMock(SubscriberAttributeManager::class);
        $this->subscriptionManagerMock = $this->createMock(SubscriptionManager::class);
        $this->subscriberRepositoryMock = $this->createMock(SubscriberRepository::class);
        $this->csvImporterMock = $this->createMock(CsvToDtoImporter::class);
        $this->attributeDefinitionRepositoryMock = $this->createMock(SubscriberAttributeDefinitionRepository::class);
        $this->messageBusMock = $this->createMock(MessageBusInterface::class);
        $entityManager = $this->createMock(EntityManagerInterface::class);
        $this->blacklistRepositoryMock = $this->createMock(UserBlacklistRepository::class);
        $this->emailTldValidatorMock = $this->createMock(EmailTldValidator::class);
        $this->emailTldValidatorMock->method('hasKnownTld')->willReturn(true);

        $this->subject = new SubscriberCsvImporter(
            subscriberManager: $this->subscriberManagerMock,
            attributeManager: $this->attributeManagerMock,
            subscriptionManager: $this->subscriptionManagerMock,
            subscriberRepository: $this->subscriberRepositoryMock,
            csvToDtoImporter: $this->csvImporterMock,
            entityManager: $entityManager,
            translator: new Translator('en'),
            messageBus: $this->messageBusMock,
            subscriberHistoryManager: $this->createMock(SubscriberHistoryManager::class),
            blacklistRepository: $this->blacklistRepositoryMock,
            emailTldValidator: $this->emailTldValidatorMock,
        );
    }

    public function testImportFromCsvCreatesNewSubscribers(): void
    {
        $csvContent = "email,confirmed,html_email,blacklisted,disabled,extra_data,first_name\n";
        $csvContent .= "test@example.com,1,1,0,0,\"Some extra data\",John\n";
        $csvContent .= "another@example.com,0,0,1,1,\"More data\",Jane\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test');

        file_put_contents($tempFile, $csvContent);

        $uploadedFile = $this->createMock(UploadedFile::class);

        $uploadedFile->method('getRealPath')
            ->willReturn($tempFile);

        $attributeDefinition = $this->createMock(SubscriberAttributeDefinition::class);

        $attributeDefinition->method('getName')
            ->willReturn('first_name');

        $attributeDefinition->method('getId')
            ->willReturn(1);

        $this->attributeDefinitionRepositoryMock
            ->method('findOneByName')
            ->with('first_name')
            ->willReturn($attributeDefinition);

        $subscriber1 = $this->createMock(Subscriber::class);
        $subscriber1->method('getId')->willReturn(1);

        $subscriber2 = $this->createMock(Subscriber::class);
        $subscriber2->method('getId')->willReturn(2);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->willReturn(null);

        $importDto1 = new ImportSubscriberDto(
            email: 'test@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
        );

        $importDto1->extraData = 'Some extra data';
        $importDto1->extraAttributes = ['first_name' => 'John'];

        $importDto2 = new ImportSubscriberDto(
            email: 'another@example.com',
            confirmed: false,
            htmlEmail: false,
            disabled: true
        );

        $importDto2->extraData = 'More data';
        $importDto2->extraAttributes = ['first_name' => 'Jane'];

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$importDto1, $importDto2],
                'errors' => [],
            ]);

        $createdSubscribers = [];

        $this->subscriberManagerMock
            ->expects($this->exactly(2))
            ->method('createFromImport')
            ->willReturnCallback(
                function () use (
                    &$createdSubscribers,
                    $subscriber1,
                    $subscriber2
                ): Subscriber {
                    $subscriber = count($createdSubscribers) === 0
                        ? $subscriber1
                        : $subscriber2;

                    $createdSubscribers[] = $subscriber;

                    return $subscriber;
                }
            );

        $processedSubscribers = [];

        $this->attributeManagerMock
            ->expects($this->exactly(2))
            ->method('processAttributes')
            ->willReturnCallback(
                function (Subscriber $subscriber) use (&$processedSubscribers): void {
                    $processedSubscribers[] = $subscriber;
                }
            );

        $options = new SubscriberImportOptions();

        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(
            [$subscriber1, $subscriber2],
            $createdSubscribers,
        );

        $this->assertSame(
            [$subscriber1, $subscriber2],
            $processedSubscribers,
        );

        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        unlink($tempFile);
    }

    public function testImportFromCsvUpdatesExistingSubscribers(): void
    {
        $csvContent = "email,confirmed,html_email,blacklisted,disabled,extra_data\n";
        $csvContent .= "existing@example.com,1,1,0,0,\"Updated data\"\n";

        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test');
        file_put_contents($tempFile, $csvContent);

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $existingSubscriber = $this->createMock(Subscriber::class);
        $existingSubscriber->method('getId')->willReturn(1);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->with('existing@example.com')
            ->willReturn($existingSubscriber);

        $this->subscriberRepositoryMock
            ->method('findOneByForeignKey')
            ->willReturn(null);

        $importDto = new ImportSubscriberDto(
            email: 'existing@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
        );
        $importDto->extraData = 'Updated data';
        $importDto->extraAttributes = [];

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$importDto],
                'errors' => []
            ]);

        $this->subscriberManagerMock
            ->expects($this->once())
            ->method('updateFromImport')
            ->with($existingSubscriber, $importDto)
            ->willReturn(new ChangeSetDto(
                [
                    'extra_data' => [null, 'Updated data'],
                    'confirmed' => [false, true],
                    'html_email' => [false, true],
                    'blacklisted' => [true, false],
                    'disabled' => [true, false],
                ]
            ));

        $this->attributeManagerMock
            ->expects($this->once())
            ->method('processAttributes')
            ->with($existingSubscriber);

        $options = new SubscriberImportOptions(updateExisting: true);
        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        unlink($tempFile);
    }

    public function testImportResolvesByForeignKeyWhenProvidedAndMatches(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_fk');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled,foreignkey\n" .
            "user@example.com,1,1,0,0,EXT-123\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $existingByFk = $this->createMock(Subscriber::class);
        $existingByFk->method('getId')->willReturn(10);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->with('user@example.com')
            ->willReturn(null);

        $this->subscriberRepositoryMock
            ->method('findOneByForeignKey')
            ->with('EXT-123')
            ->willReturn($existingByFk);

        $dto = new ImportSubscriberDto(
            email: 'user@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
            extraData: null,
            extraAttributes: [],
            foreignKey: 'EXT-123',
        );

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$dto],
                'errors' => []
            ]);

        $this->subscriberManagerMock
            ->expects($this->once())
            ->method('updateFromImport')
            ->with($existingByFk, $dto)
            ->willReturn(new ChangeSetDto());

        $this->attributeManagerMock
            ->expects($this->once())
            ->method('processAttributes')
            ->with($existingByFk);

        $options = new SubscriberImportOptions(updateExisting: true);
        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        unlink($tempFile);
    }

    public function testImportConflictWhenEmailAndForeignKeyReferToDifferentSubscribers(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_fk_conflict');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled,foreignkey\n" .
            "conflict@example.com,1,1,0,0,EXT-999\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $byEmail = $this->createMock(Subscriber::class);
        $byEmail->method('getId')->willReturn(1);
        $byFk = $this->createMock(Subscriber::class);
        $byFk->method('getId')->willReturn(2);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->with('conflict@example.com')
            ->willReturn($byEmail);

        $this->subscriberRepositoryMock
            ->method('findOneByForeignKey')
            ->with('EXT-999')
            ->willReturn($byFk);

        $dto = new ImportSubscriberDto(
            email: 'conflict@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
            extraData: null,
            extraAttributes: [],
            foreignKey: 'EXT-999',
        );

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$dto],
                'errors' => []
            ]);

        $this->subscriberManagerMock
            ->expects($this->never())
            ->method('createFromImport');
        $this->subscriberManagerMock
            ->expects($this->never())
            ->method('updateFromImport');

        $options = new SubscriberImportOptions(updateExisting: true);
        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(0, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(1, $result['skipped']);
        $this->assertCount(1, $result['errors']);
        $this->assertSame('Conflict: email and foreign key refer to different subscribers.', $result['errors'][0]);

        unlink($tempFile);
    }

    public function testImportResolvesByEmailWhenForeignKeyNotFound(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_fk_email');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled,foreignkey\n" .
            "existing@example.com,1,1,0,0,EXT-404\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $existingByEmail = $this->createMock(Subscriber::class);
        $existingByEmail->method('getId')->willReturn(5);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->with('existing@example.com')
            ->willReturn($existingByEmail);

        $this->subscriberRepositoryMock
            ->method('findOneByForeignKey')
            ->with('EXT-404')
            ->willReturn(null);

        $dto = new ImportSubscriberDto(
            email: 'existing@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
            extraData: null,
            extraAttributes: [],
            foreignKey: 'EXT-404',
        );

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$dto],
                'errors' => []
            ]);

        $this->subscriberManagerMock
            ->expects($this->once())
            ->method('updateFromImport')
            ->with($existingByEmail, $dto)
            ->willReturn(new ChangeSetDto());

        $this->attributeManagerMock
            ->expects($this->once())
            ->method('processAttributes')
            ->with($existingByEmail);

        $options = new SubscriberImportOptions(updateExisting: true);
        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        unlink($tempFile);
    }

    public function testImportCreatesNewWhenNeitherEmailNorForeignKeyFound(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_fk_create');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled,foreignkey\n" .
            "new@example.com,0,1,0,0,NEW-KEY\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $this->subscriberRepositoryMock
            ->method('findOneByEmail')
            ->with('new@example.com')
            ->willReturn(null);

        $this->subscriberRepositoryMock
            ->method('findOneByForeignKey')
            ->with('NEW-KEY')
            ->willReturn(null);

        $dto = new ImportSubscriberDto(
            email: 'new@example.com',
            confirmed: false,
            htmlEmail: true,
            disabled: false,
            extraData: null,
            extraAttributes: [],
            foreignKey: 'NEW-KEY',
        );

        $this->csvImporterMock
            ->method('parseAndValidate')
            ->with($tempFile)
            ->willReturn([
                'valid' => [$dto],
                'errors' => []
            ]);

        $created = $this->createMock(Subscriber::class);
        $created->method('getId')->willReturn(100);

        $this->subscriberManagerMock
            ->expects($this->once())
            ->method('createFromImport')
            ->with($dto)
            ->willReturn($created);

        $this->attributeManagerMock
            ->expects($this->once())
            ->method('processAttributes')
            ->with($created);

        $options = new SubscriberImportOptions(updateExisting: false);
        $result = $this->subject->importFromCsv($uploadedFile, $options);

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['updated']);
        $this->assertSame(0, $result['skipped']);
        $this->assertEmpty($result['errors']);

        unlink($tempFile);
    }

    public function testImportCountsSubscriberWhoseEmailIsInBlacklistTable(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_blacklist');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled\nbl@example.com,0,1,0,0\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $this->subscriberRepositoryMock->method('findOneByEmail')->willReturn(null);

        $dto = new ImportSubscriberDto(
            email: 'bl@example.com',
            confirmed: false,
            htmlEmail: true,
            disabled: false,
        );
        $this->csvImporterMock->method('parseAndValidate')->willReturn(['valid' => [$dto], 'errors' => []]);

        $created = $this->createMock(Subscriber::class);
        $created->method('getId')->willReturn(7);
        $created->method('getEmail')->willReturn('bl@example.com');
        $created->method('isBlacklisted')->willReturn(false);
        $created->expects($this->once())->method('setBlacklisted')->with(true);
        $this->subscriberManagerMock->method('createFromImport')->willReturn($created);

        $this->blacklistRepositoryMock
            ->expects($this->once())
            ->method('isEmailBlacklisted')
            ->with('bl@example.com')
            ->willReturn(true);

        $this->subscriptionManagerMock->expects($this->never())->method('addSubscriberToAList');
        $this->messageBusMock->expects($this->never())->method('dispatch');

        $result = $this->subject->importFromCsv(
            $uploadedFile,
            new SubscriberImportOptions(updateExisting: false, listIds: [1, 2])
        );

        $this->assertSame(1, $result['blacklisted']);

        unlink($tempFile);
    }

    public function testImportCountsUnknownListAsOperationalFailureNotInvalidEmail(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_unknown_list');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled\nnew@example.com,1,1,0,0\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $this->subscriberRepositoryMock->method('findOneByEmail')->willReturn(null);
        $dto = new ImportSubscriberDto(email: 'new@example.com', confirmed: true, htmlEmail: true, disabled: false);
        $this->csvImporterMock->method('parseAndValidate')->willReturn(['valid' => [$dto], 'errors' => []]);

        $created = $this->createMock(Subscriber::class);
        $created->method('getEmail')->willReturn('new@example.com');
        $this->subscriberManagerMock->method('createFromImport')->willReturn($created);
        $this->subscriptionManagerMock->method('addSubscriberToAList')
            ->willThrowException(new SubscriptionCreationException('Subscriber list not found.', 404));

        $result = $this->subject->importFromCsv(
            $uploadedFile,
            new SubscriberImportOptions(updateExisting: false, listIds: [99])
        );

        $this->assertSame(1, $result['failed']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(0, $result['invalid_email']);
        $this->assertCount(1, $result['errors']);

        unlink($tempFile);
    }

    public function testImportIgnoresBlacklistedFlagWhenEmailIsNotInBlacklistTable(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_flag_only');
        file_put_contents($tempFile, "email,confirmed,html_email,blacklisted,disabled\nflag@example.com,1,1,1,0\n");

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $this->subscriberRepositoryMock->method('findOneByEmail')->willReturn(null);

        $dto = new ImportSubscriberDto(
            email: 'flag@example.com',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
        );
        $this->csvImporterMock->method('parseAndValidate')->willReturn(['valid' => [$dto], 'errors' => []]);

        $created = $this->createMock(Subscriber::class);
        $created->method('getId')->willReturn(8);
        $created->method('getEmail')->willReturn('flag@example.com');
        $created->method('isBlacklisted')->willReturn(true);
        $created->expects($this->never())->method('setBlacklisted');
        $this->subscriberManagerMock->method('createFromImport')->willReturn($created);

        $this->blacklistRepositoryMock->method('isEmailBlacklisted')->willReturn(false);

        $this->subscriptionManagerMock->expects($this->once())->method('addSubscriberToAList');

        $result = $this->subject->importFromCsv(
            $uploadedFile,
            new SubscriberImportOptions(updateExisting: false, listIds: [1])
        );

        $this->assertSame(0, $result['blacklisted']);

        unlink($tempFile);
    }

    public function testImportSkipsEmailWithUnknownTopLevelDomain(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_tld');
        file_put_contents(
            $tempFile,
            "email,confirmed,html_email,blacklisted,disabled\nuser@example.invalidtld,1,1,0,0\n"
        );

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $dto = new ImportSubscriberDto(
            email: 'user@example.invalidtld',
            confirmed: true,
            htmlEmail: true,
            disabled: false,
        );
        $this->csvImporterMock->method('parseAndValidate')->willReturn(['valid' => [$dto], 'errors' => []]);

        $validator = $this->createMock(EmailTldValidator::class);
        $validator->expects($this->once())->method('hasKnownTld')
            ->with('user@example.invalidtld')->willReturn(false);
        $subject = $this->subjectWith($validator);

        $this->subscriberManagerMock->expects($this->never())->method('createFromImport');

        $result = $subject->importFromCsv($uploadedFile, new SubscriberImportOptions(listIds: [1]));

        $this->assertSame(0, $result['created']);
        $this->assertSame(1, $result['skipped']);
        $this->assertSame(1, $result['invalid_email']);
        $this->assertSame(['Invalid email: user@example.invalidtld'], $result['errors']);

        unlink($tempFile);
    }

    public function testImportKeepsUnknownTopLevelDomainEmailWithInvalidPrefixWhenNotSkipping(): void
    {
        $tempFile = tempnam(sys_get_temp_dir(), 'csv_test_tld_keep');
        file_put_contents(
            $tempFile,
            "email,confirmed,html_email,blacklisted,disabled\nuser@example.invalidtld,1,1,0,0\n"
        );

        $uploadedFile = $this->createMock(UploadedFile::class);
        $uploadedFile->method('getRealPath')->willReturn($tempFile);

        $dto = new ImportSubscriberDto(
            email: 'user@example.invalidtld',
            confirmed: false,
            htmlEmail: true,
            disabled: false,
        );
        $this->csvImporterMock->method('parseAndValidate')->willReturn(['valid' => [$dto], 'errors' => []]);
        $this->subscriberRepositoryMock->method('findOneByEmail')->willReturn(null);

        $validator = $this->createMock(EmailTldValidator::class);
        $validator->method('hasKnownTld')->willReturn(false);
        $subject = $this->subjectWith($validator);

        $created = $this->createMock(Subscriber::class);
        $created->method('getId')->willReturn(9);
        $created->method('getEmail')->willReturn('invalid_user@example.invalidtld');
        $this->subscriberManagerMock->expects($this->once())->method('createFromImport')
            ->with($this->callback(
                fn (ImportSubscriberDto $d) => $d->email === 'invalid_user@example.invalidtld'
                    && $d->sendConfirmation === false
            ))
            ->willReturn($created);
        $this->messageBusMock->expects($this->never())->method('dispatch');

        $result = $subject->importFromCsv(
            $uploadedFile,
            new SubscriberImportOptions(listIds: [1], skipInvalidEmail: false)
        );

        $this->assertSame(1, $result['created']);
        $this->assertSame(0, $result['invalid_email']);

        unlink($tempFile);
    }

    private function subjectWith(EmailTldValidator $validator): SubscriberCsvImporter
    {
        return new SubscriberCsvImporter(
            subscriberManager: $this->subscriberManagerMock,
            attributeManager: $this->attributeManagerMock,
            subscriptionManager: $this->subscriptionManagerMock,
            subscriberRepository: $this->subscriberRepositoryMock,
            csvToDtoImporter: $this->csvImporterMock,
            entityManager: $this->createMock(EntityManagerInterface::class),
            translator: new Translator('en'),
            messageBus: $this->messageBusMock,
            subscriberHistoryManager: $this->createMock(SubscriberHistoryManager::class),
            blacklistRepository: $this->blacklistRepositoryMock,
            emailTldValidator: $validator,
        );
    }
}
