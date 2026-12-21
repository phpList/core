<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service\Processor;

use InvalidArgumentException;
use PhpList\Core\Domain\Messaging\Service\BounceProcessingServiceInterface;
use PhpList\Core\Domain\Messaging\Service\Processor\PopBounceProcessor;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Translation\Translator;

class PopBounceProcessorTest extends TestCase
{
    private BounceProcessingServiceInterface&MockObject $service;
    private InputInterface&MockObject $input;
    private SymfonyStyle&MockObject $io;

    protected function setUp(): void
    {
        $this->service = $this->createMock(BounceProcessingServiceInterface::class);
        $this->input = $this->createMock(InputInterface::class);
        $this->io = $this->createMock(SymfonyStyle::class);
    }

    public function testGetProtocol(): void
    {
        $processor = new PopBounceProcessor($this->service, 'mail.example.com', 995, 'INBOX', new Translator('en'));
        $this->assertSame('pop', $processor->getProtocol());
    }

    public function testProcessWithMultipleMailboxesAndDefaults(): void
    {
        $translator = new Translator('en');
        $processor = new PopBounceProcessor($this->service, 'pop.example.com', 110, 'INBOX, ,Custom', $translator);

        $this->input->method('getOption')->willReturnMap([
            ['test', true],
            ['maximum', 100],
        ]);

        $this->io->expects($this->exactly(3))->method('section');
        $this->io->expects($this->exactly(3))->method('writeln');

        $this->service->expects($this->exactly(3))
            ->method('processMailbox')
            ->willReturnCallback(function (string $mailbox, int $max, bool $test) {
                $expectedThird = '{pop.example.com:110/imap/ssl}Custom';
                $expectedFirst = '{pop.example.com:110/imap/ssl}INBOX';
                $this->assertSame(100, $max);
                $this->assertTrue($test);
                if ($mailbox === $expectedFirst) {
                    return 'A';
                }
                if ($mailbox === $expectedThird) {
                    return 'C';
                }
                $this->fail('Unexpected mailbox: ' . $mailbox);
            });

        $result = $processor->process($this->input, $this->io);
        $this->assertSame('AAC', $result);
    }

    /** @dataProvider connectionSettingsProvider */
    public function testConnectionFlagsAreBuiltFromSettings(
        string $protocol,
        string $encryption,
        bool $validateCert,
        string $expectedMailbox,
    ): void {
        $processor = new PopBounceProcessor(
            $this->service,
            'pop.example.com',
            995,
            'INBOX',
            new Translator('en'),
            $protocol,
            $encryption,
            $validateCert,
        );
        $this->input->method('getOption')->willReturnMap([
            ['test', false],
            ['maximum', 10],
        ]);

        $this->service->expects($this->once())
            ->method('processMailbox')
            ->with($expectedMailbox, 10, false)
            ->willReturn('OK');

        $this->assertSame('OK', $processor->process($this->input, $this->io));
    }

    public static function connectionSettingsProvider(): array
    {
        return [
            'phplist3 "995/pop3/ssl/novalidate-cert"' => [
                'pop3', 'ssl', false, '{pop.example.com:995/pop3/ssl/novalidate-cert}INBOX',
            ],
            'implicit tls' => ['imap', 'tls', true, '{pop.example.com:995/imap/ssl}INBOX'],
            'starttls' => ['IMAP', 'starttls', true, '{pop.example.com:995/imap/tls}INBOX'],
            'no encryption' => ['pop3', '', true, '{pop.example.com:995/pop3/notls}INBOX'],
        ];
    }

    /** @dataProvider invalidSettingsProvider */
    public function testUnsupportedSettingsAreRejected(string $protocol, string $encryption): void
    {
        $processor = new PopBounceProcessor(
            $this->service,
            'pop.example.com',
            995,
            'INBOX',
            new Translator('en'),
            $protocol,
            $encryption,
        );
        $this->service->expects($this->never())->method('processMailbox');

        $this->expectException(InvalidArgumentException::class);
        $processor->process($this->input, $this->io);
    }

    public static function invalidSettingsProvider(): array
    {
        return [
            'unknown protocol' => ['nntp', 'ssl'],
            'unknown encryption' => ['imap', 'whatever'],
        ];
    }
}
