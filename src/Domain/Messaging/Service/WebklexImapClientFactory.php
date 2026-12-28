<?php

declare(strict_types=1);

namespace PhpList\Core\Domain\Messaging\Service;

use InvalidArgumentException;
use Webklex\PHPIMAP\Client;
use Webklex\PHPIMAP\ClientManager;
use Webklex\PHPIMAP\Exceptions\MaskNotFoundException;

class WebklexImapClientFactory
{
    private ClientManager $clientManager;
    private string $mailbox;
    private string $host;
    private string $username;
    private string $password;
    private string $protocol;
    private int $port;
    private string $encryption;

    public function __construct(
        ClientManager $clientManager,
        string $mailbox,
        string $host,
        string $username,
        string $password,
        string $protocol,
        int $port,
        string $encryption = 'ssl',
        private readonly bool $validateCert = true,
    ) {
        $this->clientManager = $clientManager;
        $this->mailbox = $mailbox;
        $this->host = $host;
        $this->username = $username;
        $this->password = $password;
        $this->protocol = $protocol;
        $this->port = $port;
        $this->encryption = $encryption;
    }

    /**
     * @param array<string,mixed> $config
     * @throws MaskNotFoundException
     */
    public function make(array $config): Client
    {
        return $this->clientManager->make($config);
    }

    public function makeForMailbox(): Client
    {
        // without the imap extension (the only case this reader is used) Webklex can only speak IMAP
        if (!in_array(strtolower(trim($this->protocol)), ['imap', 'imap4', 'imap4rev1'], true)) {
            throw new InvalidArgumentException(sprintf(
                'BOUNCE_IMAP_PROTOCOL "%s" needs the PHP imap extension; without it only "imap" is supported.',
                $this->protocol
            ));
        }

        return $this->make([
            'host'          => $this->host,
            'port'          => $this->port,
            'encryption'    => $this->encryption,
            'validate_cert' => $this->validateCert,
            'username'      => $this->username,
            'password'      => $this->password,
            'protocol'      => $this->protocol,
        ]);
    }

    public function getFolderName(): string
    {
        return $this->parseMailbox($this->mailbox)[1];
    }

    private function parseMailbox(string $mailbox): array
    {
        if (str_contains($mailbox, '#')) {
            [$host, $folder] = explode('#', $mailbox, 2);
            $host = trim($host);
            $folder = trim($folder) ?: 'INBOX';
            return [$host, $folder];
        }
        return [trim($mailbox), 'INBOX'];
    }
}
