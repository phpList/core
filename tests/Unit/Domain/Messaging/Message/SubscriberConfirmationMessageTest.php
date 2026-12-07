<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Message;

use PhpList\Core\Domain\Messaging\Message\SubscriberConfirmationMessage;
use PHPUnit\Framework\TestCase;

class SubscriberConfirmationMessageTest extends TestCase
{
    public function testGettersReturnCorrectValues(): void
    {
        $email = 'test@example.com';
        $uniqueId = 'abc123';
        $htmlEmail = true;

        $message = new SubscriberConfirmationMessage($email, $uniqueId, $htmlEmail);

        $this->assertSame($email, $message->getEmail());
        $this->assertSame($uniqueId, $message->getUniqueId());
        $this->assertTrue($message->hasHtmlEmail());
    }

    public function testDefaultHtmlEmailIsFalse(): void
    {
        $email = 'test@example.com';
        $uniqueId = 'abc123';

        $message = new SubscriberConfirmationMessage($email, $uniqueId);

        $this->assertFalse($message->hasHtmlEmail());
    }

    public function testLocaleDefaultsToNullAndCanBeSet(): void
    {
        $this->assertNull((new SubscriberConfirmationMessage('a@example.com', 'abc'))->getLocale());
        $this->assertSame('de', (new SubscriberConfirmationMessage('a@example.com', 'abc', false, 'de'))->getLocale());
    }

    public function testPayloadQueuedBeforeLocaleWasAddedStillDeserializes(): void
    {
        $class = SubscriberConfirmationMessage::class;
        $private = static fn (string $name): string => sprintf(
            's:%d:"%s";',
            strlen($class) + strlen($name) + 2,
            "\0" . $class . "\0" . $name
        );
        // serialized as it was before the locale property existed
        $payload = sprintf(
            'O:%d:"%s":3:{%ss:13:"a@example.com";%ss:3:"abc";%sb:1;}',
            strlen($class),
            $class,
            $private('email'),
            $private('uniqueId'),
            $private('htmlEmail')
        );

        $message = unserialize($payload);

        $this->assertInstanceOf($class, $message);
        $this->assertSame('a@example.com', $message->getEmail());
        $this->assertNull($message->getLocale());
    }
}
