<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Messaging\Service;

use PhpList\Core\Domain\Messaging\Service\AttachmentDownloadTokenService;
use PHPUnit\Framework\TestCase;

final class AttachmentDownloadTokenServiceTest extends TestCase
{
    public function testRoundTrip(): void
    {
        $service = new AttachmentDownloadTokenService('secret');

        $this->assertSame('abc', $service->verify(5, $service->create(5, 'abc')));
        $this->assertSame('forwarded', $service->verify(5, $service->create(5, 'forwarded')));
    }

    public function testRejectsOtherAttachmentTamperingAndMalformedTokens(): void
    {
        $service = new AttachmentDownloadTokenService('secret');
        $token = $service->create(5, 'abc');

        $this->assertNull($service->verify(6, $token));
        $this->assertNull($service->verify(5, 'xyz' . substr($token, 3)));
        $this->assertNull($service->verify(5, 'abc'));
        $this->assertNull($service->verify(5, '.' . substr($token, 4)));
        $this->assertNull($service->verify(5, ''));
        $this->assertNull((new AttachmentDownloadTokenService('other'))->verify(5, $token));
    }
}
