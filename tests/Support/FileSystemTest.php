<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\FileSystem;
use Larmias\Support\FileSystem\FileNotFoundException;
use PHPUnit\Framework\Attributes\Group;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FileSystemTest extends TestCase
{
    private FileSystem $fs;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fs = new FileSystem();
    }

    public function testExistsAndMissing(): void
    {
        $path = $this->tempFile('example.txt');

        $this->assertTrue($this->fs->missing($path));
        file_put_contents($path, 'content');
        $this->assertTrue($this->fs->exists($path));
        $this->assertFalse($this->fs->missing($path));
    }

    public function testGetAndSharedGet(): void
    {
        $path = $this->tempFile('read.txt');
        file_put_contents($path, 'hello');

        $this->assertSame('hello', $this->fs->get($path));
        $this->assertSame('hello', $this->fs->get($path, true));
        $this->assertSame('hello', $this->fs->sharedGet($path));
    }

    public function testGetMissingFileThrows(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->fs->get($this->tempFile('missing.txt'));
    }

    public function testGetRequirePassesDataAndReturnsValue(): void
    {
        $path = $this->tempFile('config.php');
        file_put_contents($path, '<?php return $name . ":" . $count;');

        $oncePath = $this->tempFile('config-once.php');
        file_put_contents($oncePath, '<?php return $name . ":" . $count;');
        $this->assertSame('larmias:3', $this->fs->getRequire($path, ['name' => 'larmias', 'count' => 3]));
        $this->assertSame('larmias:4', $this->fs->requireOnce($oncePath, ['name' => 'larmias', 'count' => 4]));
    }

    public function testGetRequireMissingFileThrows(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->fs->getRequire($this->tempFile('missing.php'));
    }

    public function testRequireOnceMissingFileThrows(): void
    {
        $this->expectException(FileNotFoundException::class);
        $this->fs->requireOnce($this->tempFile('missing-once.php'));
    }

    public function testLines(): void
    {
        $path = $this->tempFile('lines.txt');
        file_put_contents($path, "first\nsecond\nthird\n");

        $lines = iterator_to_array($this->fs->lines($path));
        $this->assertSame(['first', 'second', 'third'], array_slice(array_values($lines), 0, 3));
        $this->assertSame('', end($lines));
    }

    public function testLinesMissingFileThrows(): void
    {
        $this->expectException(FileNotFoundException::class);
        iterator_to_array($this->fs->lines($this->tempFile('missing-lines.txt')));
    }

    public function testHash(): void
    {
        $path = $this->tempFile('hash.txt');
        file_put_contents($path, 'content');

        $this->assertSame(md5('content'), $this->fs->hash($path));
        $this->assertSame(32, strlen($this->fs->hash($path)));
    }

    public function testPutAppendAndPrepend(): void
    {
        $path = $this->tempFile('write.txt');

        $this->assertSame(5, $this->fs->put($path, 'first'));
        $this->assertSame(7, $this->fs->append($path, '-second'));
        $this->assertSame(19, $this->fs->prepend($path, 'before-'));
        $this->assertSame('before-first-second', $this->fs->get($path));

        $newPath = $this->tempFile('new.txt');
        $this->fs->prepend($newPath, 'created');
        $this->assertSame('created', $this->fs->get($newPath));
    }

    public function testReplaceAndReplaceInFile(): void
    {
        $path = $this->tempFile('replace.txt');
        file_put_contents($path, 'old value');

        $this->fs->replaceInFile('old', 'new', $path);
        $this->assertSame('new value', $this->fs->get($path));

        $this->fs->replace($path, 'atomic');
        $this->assertSame('atomic', $this->fs->get($path));
    }

    public function testChmod(): void
    {
        $path = $this->tempFile('chmod.txt');
        file_put_contents($path, 'content');

        $this->assertMatchesRegularExpression('/^\d{4}$/', $this->fs->chmod($path));
        $this->assertIsBool($this->fs->chmod($path, 0600));
    }

    public function testDeleteMoveAndCopy(): void
    {
        $path = $this->tempFile('source.txt');
        file_put_contents($path, 'content');

        $copied = $this->tempFile('copied.txt');
        $this->assertTrue($this->fs->copy($path, $copied));
        $this->assertSame('content', $this->fs->get($copied));

        $moved = $this->tempFile('moved.txt');
        $this->assertTrue($this->fs->move($copied, $moved));
        $this->assertFalse($this->fs->exists($copied));
        $this->assertTrue($this->fs->exists($moved));

        $this->assertTrue($this->fs->delete([$path, $moved]));
        $this->assertFalse($this->fs->delete($path));
    }

    public function testPathInfoMethods(): void
    {
        $path = $this->tempFile('archive.tar.gz');
        file_put_contents($path, '{}');

        $this->assertSame('archive.tar', $this->fs->name($path));
        $this->assertSame('archive.tar.gz', $this->fs->basename($path));
        $this->assertSame($this->tempDir, $this->fs->dirname($path));
        $this->assertSame('gz', $this->fs->extension($path));
        $this->assertSame('file', $this->fs->type($path));
        $this->assertIsString($this->fs->mimeType($path));
        $this->assertSame(2, $this->fs->size($path));
        $this->assertIsInt($this->fs->lastModified($path));
    }

    public function testFileStateChecks(): void
    {
        $path = $this->tempFile('state.txt');
        file_put_contents($path, 'content');

        $this->assertTrue($this->fs->isFile($path));
        $this->assertFalse($this->fs->isDirectory($path));
        $this->assertTrue($this->fs->isReadable($path));
        $this->assertTrue($this->fs->isWritable($path));
        $this->assertTrue($this->fs->isDirectory($this->tempDir));
    }

    public function testGlob(): void
    {
        file_put_contents($this->tempFile('a.txt'), 'a');
        file_put_contents($this->tempFile('b.php'), 'b');

        $files = $this->fs->glob($this->tempDir . '/*.txt');

        $this->assertIsArray($files);
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('a.txt', $files[0]);
    }

    public function testFilesAllFilesAndDirectories(): void
    {
        mkdir($this->tempDir . '/nested');
        file_put_contents($this->tempDir . '/top.php', 'top');
        file_put_contents($this->tempDir . '/.hidden', 'hidden');
        file_put_contents($this->tempDir . '/nested/inner.txt', 'inner');

        $files = $this->fs->files($this->tempDir);
        $this->assertCount(1, $files);
        $this->assertStringEndsWith('top.php', $files[0]->getPathname());

        $hiddenFiles = $this->fs->files($this->tempDir, true);
        $this->assertGreaterThanOrEqual(count($files), count($hiddenFiles));

        $phpFiles = $this->fs->files([$this->tempDir], false, '*.php');
        $this->assertCount(1, $phpFiles);

        $allFiles = $this->fs->allFiles($this->tempDir);
        $this->assertCount(2, $allFiles);
        $this->assertContains('inner.txt', array_map(static fn ($file) => $file->getFilename(), $allFiles));

        $directories = $this->fs->directories($this->tempDir);
        $this->assertContains($this->tempDir . '/nested', $directories);
    }

    public function testMakeAndEnsureDirectoryExists(): void
    {
        $path = $this->tempDir . '/one/two';

        $this->assertFalse($this->fs->isDirectory($path));
        $this->assertTrue($this->fs->makeDirectory($path, 0755, true));
        $this->fs->ensureDirectoryExists($path);
        $this->assertTrue($this->fs->isDirectory($path));
        $this->assertFalse(@$this->fs->makeDirectory($path, 0755, false, false));
    }

    public function testDirectoryCopyMoveAndDelete(): void
    {
        $source = $this->tempDir . '/source';
        mkdir($source . '/nested', 0777, true);
        file_put_contents($source . '/root.txt', 'root');
        file_put_contents($source . '/nested/inner.txt', 'inner');

        $copy = $this->tempDir . '/copy';
        $this->assertTrue($this->fs->copyDirectory($source, $copy));
        $this->assertSame('inner', file_get_contents($copy . '/nested/inner.txt'));
        $this->assertFalse($this->fs->copyDirectory($this->tempFile('missing-dir'), $copy));

        $this->assertTrue($this->fs->cleanDirectory($copy));
        $this->assertTrue($this->fs->isDirectory($copy));
        $this->assertSame([], $this->fs->allFiles($copy));

        $target = $this->tempDir . '/target';
        mkdir($target);
        file_put_contents($target . '/old.txt', 'old');
        $this->assertTrue($this->fs->moveDirectory($source, $target, true));
        $this->assertFalse($this->fs->exists($source));
        $this->assertSame('inner', file_get_contents($target . '/nested/inner.txt'));

        $this->assertTrue($this->fs->deleteDirectories($this->tempDir));
        $this->assertSame([], $this->fs->directories($this->tempDir));
        $this->assertFalse($this->fs->deleteDirectory($this->tempDir . '/gone'));
    }
}
