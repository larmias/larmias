<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\FileSystem\Finder;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FinderTest extends TestCase
{
    private string $findDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->findDir = $this->tempDir . '/tree';
        mkdir($this->findDir . '/sub', 0777, true);
        mkdir($this->findDir . '/skip', 0777, true);

        file_put_contents($this->findDir . '/a.php', 'a');
        file_put_contents($this->findDir . '/b.txt', 'b');
        file_put_contents($this->findDir . '/.hidden.php', 'hidden');
        file_put_contents($this->findDir . '/sub/c.php', 'c');
        file_put_contents($this->findDir . '/sub/d.txt', 'd');
        file_put_contents($this->findDir . '/skip/e.php', 'e');
    }

    public function testIncludeAndFiles(): void
    {
        $files = Finder::create()->include($this->findDir)->files();

        $this->assertCount(6, $files);
        $this->assertContains('a.php', $this->names($files));
        $this->assertContains('c.php', $this->names($files));
    }

    public function testIncludeExtension(): void
    {
        $files = Finder::create()->include($this->findDir)->includeExt('php')->files();

        $this->assertCount(4, $files);
        $this->assertContains('a.php', $this->names($files));
        $this->assertNotContains('b.txt', $this->names($files));
    }

    public function testExcludeExtensionAndFile(): void
    {
        $files = Finder::create()
            ->include($this->findDir)
            ->excludeExt(['txt'])
            ->excludeFile(['a.php'])
            ->files();

        $names = $this->names($files);
        $this->assertNotContains('a.php', $names);
        $this->assertNotContains('b.txt', $names);
        $this->assertNotContains('d.txt', $names);
        $this->assertContains('c.php', $names);
    }

    public function testIncludeFile(): void
    {
        $files = Finder::create()->include($this->findDir)->includeFile(['a.php', 'd.txt'])->files();

        $names = $this->names($files);
        sort($names);
        $this->assertSame(['a.php', 'd.txt'], $names);
    }

    public function testExcludeDirectory(): void
    {
        $files = Finder::create()->include($this->findDir)->exclude('skip')->files();

        $this->assertNotContains('e.php', $this->names($files));
        $this->assertContains('a.php', $this->names($files));
    }

    public function testIncludeGlobPath(): void
    {
        $files = Finder::create()->include($this->findDir . '/*.txt')->files();

        $this->assertSame(['b.txt'], $this->names($files));
    }

    public function testOptionsAreMergedAndDepthIsAccepted(): void
    {
        $finder = Finder::create()
            ->include($this->findDir)
            ->includeExt('php')
            ->includeExt(['txt'])
            ->depth(1);

        $this->assertNotEmpty($finder->files());
    }

    public function testUnknownOptionThrows(): void
    {
        $this->expectException(RuntimeException::class);

        Finder::create()->unknownOption('value');
    }

    private function names(iterable $files): array
    {
        $names = [];
        foreach ($files as $file) {
            $names[] = $file->getFilename();
        }
        return $names;
    }
}
