<?php

declare(strict_types=1);

namespace LarmiasTest\Framework;

use DateTimeInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Di\Container;
use Larmias\Facade\AbstractFacade;
use Larmias\Framework\Facade\FileSystem;
use Larmias\Framework\Facade\Time;
use Larmias\Support\FileSystem as FileSystemSupport;
use Larmias\Support\Time\Moment;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function bin2hex;
use function is_dir;
use function random_bytes;
use function sys_get_temp_dir;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class FacadeTest extends TestCase
{
    private Container $container;

    private ?ContainerInterface $previousContainer = null;

    protected function setUp(): void
    {
        $this->previousContainer = AbstractFacade::getContainer();
        $this->container = new Container();
        AbstractFacade::setContainer($this->container);
    }

    protected function tearDown(): void
    {
        AbstractFacade::setContainer($this->previousContainer);
    }

    public function testTimeFacade(): void
    {
        $now = Time::now();
        self::assertInstanceOf(Moment::class, $now);
        self::assertInstanceOf(DateTimeInterface::class, $now->toNative());

        $parsed = Time::parse('2026-12-20 10:30:00');
        self::assertSame('2026-12-20 10:30:00', $parsed->toDateTimeString());

        $from = Time::from('2026-12-20 10:30:00', 'Y-m-d');
        self::assertSame('2026-12-20', $from->format());
        self::assertSame('Y-m-d', $from->getFormat());

        self::assertSame(0, Time::createFromTimestamp(0)->getTimestamp());
        self::assertSame('2026-12-21', $parsed->addDays(1)->toDateString());
    }

    public function testTimeFacadeResolvesContainerBinding(): void
    {
        $this->container->bind(Moment::class, static fn (): Moment => new class extends Moment {
            public function format(?string $format = null): string
            {
                return 'custom-format';
            }
        });

        self::assertSame('custom-format', Time::parse('2026-12-20 10:30:00')->format());
    }

    public function testFileSystemFacade(): void
    {
        $dir = sys_get_temp_dir() . '/larmias_fs_facade_' . bin2hex(random_bytes(4));
        $file = $dir . '/demo.txt';

        try {
            FileSystem::ensureDirectoryExists($dir);
            self::assertSame(5, FileSystem::put($file, 'hello'));
            self::assertTrue(FileSystem::exists($file));
            self::assertSame('hello', FileSystem::get($file));
            self::assertTrue(FileSystem::delete($file));
            self::assertTrue(FileSystem::missing($file));
            self::assertTrue(FileSystem::deleteDirectory($dir));
            self::assertFalse(FileSystem::exists($dir));
        } finally {
            if (is_dir($dir)) {
                (new FileSystemSupport())->deleteDirectory($dir);
            }
        }
    }

    public function testFileSystemFacadeResolvesContainerBinding(): void
    {
        $this->container->bind(FileSystemSupport::class, static fn (): FileSystemSupport => new class extends FileSystemSupport {
            public function exists(string $path): bool
            {
                return true;
            }
        });

        self::assertTrue(FileSystem::exists('/path/not/exists'));
    }
}
