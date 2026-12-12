<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\ResourceGenerator;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ResourceGeneratorTest extends TestCase
{
    public function testFromTemp(): void
    {
        $resource = ResourceGenerator::from('hello world');

        try {
            $this->assertIsResource($resource);
            $this->assertSame('hello world', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testFromMemoryWithEmptyBody(): void
    {
        $resource = ResourceGenerator::fromMemory('');

        try {
            $this->assertSame('', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testFromMemory(): void
    {
        $resource = ResourceGenerator::fromMemory('memory');

        try {
            $this->assertSame(0, ftell($resource));
            $this->assertSame('memory', stream_get_contents($resource));
        } finally {
            fclose($resource);
        }
    }

    public function testFromCustomFile(): void
    {
        $path = $this->tempFile('resource.txt');
        touch($path);

        $resource = ResourceGenerator::from('content', $path);
        fclose($resource);

        $this->assertSame('content', file_get_contents($path));
    }
}
