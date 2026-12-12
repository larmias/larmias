<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\FileLock;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FileLockTest extends TestCase
{
    public function testCreateAndLockFile(): void
    {
        $lock = FileLock::create('case', $this->tempDir . '/');

        $this->assertInstanceOf(FileLock::class, $lock);
        $this->assertFileExists($this->tempFile('case.lock'));
    }

    public function testTryLockReturnsCallbackResult(): void
    {
        $lock = new FileLock('result', $this->tempDir . '/');

        $this->assertSame('done', $lock->tryLock(static fn () => 'done'));
        $this->assertSame(42, $lock->tryLock(static fn () => 42, false));
    }

    public function testLockIsReleasedWhenCallbackThrows(): void
    {
        $lock = new FileLock('exception', $this->tempDir . '/');

        try {
            $lock->tryLock(static function () {
                throw new RuntimeException('boom');
            });
            $this->fail('Expected the callback exception to be propagated.');
        } catch (RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame('ok', $lock->tryLock(static fn () => 'ok'));
    }

    public function testLockWithWindowsStyleName(): void
    {
        $lock = new FileLock('a\b\c', $this->tempDir . '/');

        $this->assertSame('second', $lock->tryLock(static fn () => 'second'));
        $this->assertFileExists($this->tempFile('a_b_c.lock'));
    }
}
