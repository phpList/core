<?php

declare(strict_types=1);

namespace PhpList\Core\Tests\Unit\Domain\Subscription\Service;

use PhpList\Core\Domain\Subscription\Service\ArrayToDtoMapper;
use PHPUnit\Framework\TestCase;

class ArrayToDtoMapperTest extends TestCase
{
    public function testLegacyPhplist3HeadersAreMapped(): void
    {
        $dto = (new ArrayToDtoMapper())->map([
            'email' => 'A@Example.com', 'confirmed' => '1', 'html_email' => '1', 'disabled' => '0',
            'extra_data' => 'notes', 'foreignkey' => 'fk1',
        ]);

        $this->assertSame('a@example.com', $dto->email);
        $this->assertTrue($dto->htmlEmail);
        $this->assertSame('notes', $dto->extraData);
        $this->assertSame('fk1', $dto->foreignKey);
    }

    public function testProjectHeadersRetainHtmlEmailAndExtraData(): void
    {
        $dto = (new ArrayToDtoMapper())->map([
            'id' => '5', 'email' => 'a@example.com', 'confirmed' => '1', 'blacklisted' => '0', 'bounceCount' => '2',
            'htmlEmail' => '1', 'disabled' => '0', 'extraData' => 'notes', 'foreignKey' => 'fk1', 'Country' => 'AM',
        ]);

        $this->assertTrue($dto->htmlEmail);
        $this->assertSame('notes', $dto->extraData);
        $this->assertSame('fk1', $dto->foreignKey);
        $this->assertArrayNotHasKey('htmlemail', $dto->extraAttributes);
        $this->assertArrayNotHasKey('extradata', $dto->extraAttributes);
        $this->assertSame('AM', $dto->extraAttributes['country']);
    }

    public function testProjectHeaderWinsOverLegacyHeader(): void
    {
        $dto = (new ArrayToDtoMapper())->map([
            'email' => 'a@example.com', 'extra_data' => 'legacy', 'extraData' => 'project',
        ]);

        $this->assertSame('project', $dto->extraData);
    }
}
