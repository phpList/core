<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service;

use PhpList\Core\Domain\Messaging\Exception\AttachmentFileNotFoundException;
use PhpList\Core\Domain\Messaging\Exception\SubscriberNotFoundException;
use PhpList\Core\Domain\Messaging\Model\Attachment;
use PhpList\Core\Domain\Messaging\Service\AttachmentDownloadService;
use PhpList\Core\Domain\Messaging\Service\AttachmentDownloadTokenService;
use PhpList\Core\Domain\Subscription\Model\Subscriber;
use PhpList\Core\Domain\Subscription\Repository\SubscriberRepository;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Translation\Translator;

final class AttachmentDownloadServiceTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/phplist-att-dl-' . bin2hex(random_bytes(5));
        if (!is_dir($this->tempDir)) {
            mkdir($this->tempDir, 0777, true);
        }
    }

    protected function tearDown(): void
    {
        // cleanup temp directory
        if (is_dir($this->tempDir)) {
            $files = scandir($this->tempDir) ?: [];
            foreach ($files as $f) {
                if ($f === '.' || $f === '..') {
                    continue;
                }
                unlink($this->tempDir . '/' . $f);
            }
            rmdir($this->tempDir);
        }
    }

    private function makeService(SubscriberRepository $repo): AttachmentDownloadService
    {
        return new AttachmentDownloadService(
            $repo,
            new Translator('en'),
            new AttachmentDownloadTokenService('test-secret'),
            $this->tempDir
        );
    }

    private function token(int $id, string $scope): string
    {
        return (new AttachmentDownloadTokenService('test-secret'))->create($id, $scope);
    }

    private function attachmentWithFile(int $id): Attachment
    {
        file_put_contents($this->tempDir . '/secret.txt', 'secret');
        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn($id);
        $attachment->method('getFilename')->willReturn('secret.txt');
        $attachment->method('getMimeType')->willReturn('text/plain');

        return $attachment;
    }

    /** @dataProvider rejectedUidProvider */
    public function testRejectsUidsThatAreNotASignedTokenForThisAttachment(string $uid): void
    {
        $service = $this->makeService($this->createMock(SubscriberRepository::class));

        $this->expectException(SubscriberNotFoundException::class);
        $service->getDownloadable($this->attachmentWithFile(1), $uid);
    }

    public static function rejectedUidProvider(): array
    {
        $tokens = new AttachmentDownloadTokenService('test-secret');
        $foreign = new AttachmentDownloadTokenService('other');

        return [
            'bare forward literal' => ['forwarded'],
            'subscriber email' => ['alice@example.com'],
            'empty' => [''],
            'token of another attachment' => [$tokens->create(2, 'forwarded')],
            'token signed with another secret' => [$foreign->create(1, 'forwarded')],
        ];
    }

    public function testForwardTokenWorksForItsAttachmentOnly(): void
    {
        $service = $this->makeService($this->createMock(SubscriberRepository::class));

        $dl = $service->getDownloadable($this->attachmentWithFile(1), $this->token(1, 'forwarded'));
        $this->assertSame('secret.txt', $dl->filename);

        $this->expectException(SubscriberNotFoundException::class);
        $service->getDownloadable($this->attachmentWithFile(1), $this->token(2, 'forwarded'));
    }

    public function testRejectsValidTokenOfUnknownSubscriber(): void
    {
        $repo = $this->createMock(SubscriberRepository::class);
        $repo->method('findOneByUniqueId')->willReturn(null);
        $service = $this->makeService($repo);

        $this->expectException(SubscriberNotFoundException::class);
        $service->getDownloadable($this->attachmentWithFile(1), $this->token(1, 'gone'));
    }

    public function testThrowsWhenFilenameIsEmpty(): void
    {
        $subscriberRepo = $this->createMock(SubscriberRepository::class);
        $service = $this->makeService($subscriberRepo);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn(7);
        $attachment->method('getFilename')->willReturn('');

        $this->expectException(AttachmentFileNotFoundException::class);
        $service->getDownloadable($attachment, $this->token(7, 'forwarded'));
    }

    public function testThrowsWhenFileDoesNotExist(): void
    {
        $subscriberRepo = $this->createMock(SubscriberRepository::class);
        $service = $this->makeService($subscriberRepo);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn(7);
        $attachment->method('getFilename')->willReturn('missing-file.pdf');

        $this->expectException(AttachmentFileNotFoundException::class);
        $service->getDownloadable($attachment, $this->token(7, 'forwarded'));
    }

    public function testReturnsDownloadableWithExplicitMimeType(): void
    {
        $subscriberRepo = $this->createMock(SubscriberRepository::class);
        $subscriberRepo
            ->method('findOneByUniqueId')
            ->with('abc123')
            ->willReturn(new Subscriber('user@example.com'));
        $service = $this->makeService($subscriberRepo);

        $filename = 'doc.pdf';
        $content = '%PDF-1.4\n';
        file_put_contents($this->tempDir . '/' . $filename, $content);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn(7);
        $attachment->method('getFilename')->willReturn($filename);
        $attachment->method('getMimeType')->willReturn('application/pdf');

        $dl = $service->getDownloadable($attachment, $this->token(7, 'abc123'));

        $this->assertSame($filename, $dl->filename);
        $this->assertSame('application/pdf', $dl->mimeType);
        $this->assertSame(strlen($content), $dl->size);
        $this->assertSame($content, (string)$dl->content);
    }

    public function testGuessesMimeTypeAndProvidesStream(): void
    {
        $subscriberRepo = $this->createMock(SubscriberRepository::class);
        $subscriberRepo
            ->method('findOneByUniqueId')
            ->with('abc123')
            ->willReturn(new Subscriber('user@example.com'));
        $service = $this->makeService($subscriberRepo);

        $filename = 'note.txt';
        $content = "Hello, world!\n";
        file_put_contents($this->tempDir . '/' . $filename, $content);

        $attachment = $this->createMock(Attachment::class);
        $attachment->method('getId')->willReturn(7);
        $attachment->method('getFilename')->willReturn($filename);
        $attachment->method('getMimeType')->willReturn(null);

        $dl = $service->getDownloadable($attachment, $this->token(7, 'abc123'));

        $this->assertSame($filename, $dl->filename);
        // Symfony MimeTypes should detect text/plain for .txt
        $this->assertSame('text/plain', $dl->mimeType);
        $this->assertSame(strlen($content), $dl->size);
        $this->assertSame($content, (string)$dl->content);
    }
}
