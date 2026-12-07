<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\FileSystem;
use PHPUnit\Framework\TestCase as BaseTestCase;

class TestCase extends BaseTestCase
{
    /**
     * Per-test scratch directory, always removed in tearDown().
     * @var string
     */
    protected string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/larmias-support-test-' . bin2hex(random_bytes(8));
        if (!mkdir($this->tempDir, 0700, true)) {
            throw new \RuntimeException('Cannot create support test directory');
        }
    }

    protected function tearDown(): void
    {
        if (isset($this->tempDir) && is_dir($this->tempDir)) {
            (new FileSystem())->deleteDirectory($this->tempDir);
        }

        parent::tearDown();
    }

    /**
     * @param string $name
     * @return string
     */
    protected function tempFile(string $name): string
    {
        return $this->tempDir . '/' . $name;
    }
}