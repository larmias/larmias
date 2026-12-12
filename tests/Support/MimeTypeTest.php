<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\MimeType;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class MimeTypeTest extends TestCase
{
    public function testFromExtension(): void
    {
        $this->assertSame('image/jpeg', MimeType::fromExtension('jpg'));
        $this->assertSame('image/jpeg', MimeType::fromExtension('JPG'));
        $this->assertSame('application/json', MimeType::fromExtension('json'));
        $this->assertNull(MimeType::fromExtension('not-an-extension'));
    }

    public function testFromFilename(): void
    {
        $this->assertSame('text/html', MimeType::fromFilename('/tmp/index.html'));
        $this->assertSame('image/png', MimeType::fromFilename('logo.PNG'));
        $this->assertNull(MimeType::fromFilename('/tmp/no_extension'));
    }
}
