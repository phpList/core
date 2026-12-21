<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service\Processor;

use InvalidArgumentException;
use PhpList\Core\Domain\Messaging\Service\BounceProcessingServiceInterface;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

class PopBounceProcessor implements BounceProtocolProcessor
{
    private const PROTOCOLS = ['imap', 'pop3'];

    /**
     * BOUNCE_IMAP_ENCRYPTION values (as Webklex names them) mapped to the native IMAP connection flags.
     * "ssl" and "tls" are implicit TLS (e.g. port 993/995), "starttls" upgrades a plain connection.
     */
    private const ENCRYPTION_FLAGS = [
        'ssl' => '/ssl',
        'tls' => '/ssl',
        'starttls' => '/tls',
        'notls' => '/notls',
        'none' => '/notls',
        '' => '/notls',
    ];

    private BounceProcessingServiceInterface $processingService;
    private string $host;
    private int $port;
    private string $mailboxNames;
    private TranslatorInterface $translator;

    public function __construct(
        BounceProcessingServiceInterface $processingService,
        string $host,
        int $port,
        string $mailboxNames,
        TranslatorInterface $translator,
        private readonly string $protocol = 'imap',
        private readonly string $encryption = 'ssl',
        private readonly bool $validateCert = true,
    ) {
        $this->processingService = $processingService;
        $this->host = $host;
        $this->port = $port;
        $this->mailboxNames = $mailboxNames;
        $this->translator = $translator;
    }

    public function getProtocol(): string
    {
        return 'pop';
    }

    public function process(InputInterface $input, SymfonyStyle $inputOutput): string
    {
        $testMode = (bool)$input->getOption('test');
        $max = (int)$input->getOption('maximum');
        $flags = $this->connectionFlags();

        $downloadReport = '';
        foreach (explode(',', $this->mailboxNames) as $mailboxName) {
            $mailboxName = trim($mailboxName);
            if ($mailboxName === '') {
                $mailboxName = 'INBOX';
            }
            $mailbox = sprintf('{%s:%d%s}%s', $this->host, $this->port, $flags, $mailboxName);
            $inputOutput->section($this->translator->trans('Connecting to %mailbox%', ['%mailbox%' => $mailbox]));
            $inputOutput->writeln($this->translator->trans('Please do not interrupt this process'));

            $downloadReport .= $this->processingService->processMailbox(
                mailbox: $mailbox,
                max: $max,
                testMode: $testMode
            );
        }

        return $downloadReport;
    }

    /**
     * Builds the connection flags of the native IMAP mailbox string from BOUNCE_IMAP_PROTOCOL,
     * BOUNCE_IMAP_ENCRYPTION and BOUNCE_IMAP_VALIDATE_CERT, so both bounce readers use the same settings.
     * Intentional deviation from phplist3, which took these flags as part of the port setting.
     *
     * @throws InvalidArgumentException
     */
    private function connectionFlags(): string
    {
        $protocol = strtolower(trim($this->protocol));
        if (!in_array($protocol, self::PROTOCOLS, true)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported BOUNCE_IMAP_PROTOCOL "%s", use one of: %s.',
                $this->protocol,
                implode(', ', self::PROTOCOLS)
            ));
        }

        $encryption = strtolower(trim($this->encryption));
        if (!array_key_exists($encryption, self::ENCRYPTION_FLAGS)) {
            throw new InvalidArgumentException(sprintf(
                'Unsupported BOUNCE_IMAP_ENCRYPTION "%s", use one of: ssl, tls, starttls, notls.',
                $this->encryption
            ));
        }

        return '/' . $protocol . self::ENCRYPTION_FLAGS[$encryption] . ($this->validateCert ? '' : '/novalidate-cert');
    }
}
