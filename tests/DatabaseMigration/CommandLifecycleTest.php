<?php

declare(strict_types=1);

namespace LarmiasTest\DatabaseMigration;

use Larmias\Context\ArrayContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Database\Migration\Console\Command\InitCommand;
use Larmias\Di\Container;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

use function bin2hex;
use function is_dir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CommandLifecycleTest extends TestCase
{
    public function testNonEngineCommandInitializesApplicationBeforeHandle(): void
    {
        $container = new Container();
        $initialized = false;
        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturnCallback(static function () use (&$initialized): bool {
            return $initialized;
        });
        $app->expects(self::once())->method('initialize')->willReturnCallback(static function () use (&$initialized, $app): ApplicationInterface {
            $initialized = true;

            return $app;
        });

        $container->bind(ApplicationInterface::class, $app);

        $dir = $this->tempDirectory();
        $command = new InitCommand();
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute(['path' => $dir]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertTrue($initialized);
        self::assertDirectoryExists($dir);

        rmdir($dir);
    }

    public function testFallbackContextIsBoundBeforeInitialization(): void
    {
        $container = new Container();
        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturn(false);
        $app->expects(self::once())->method('initialize')->willReturnCallback(static function () use ($app, $container): ApplicationInterface {
            $context = $container->get(ContextInterface::class);
            self::assertInstanceOf(ArrayContext::class, $context);
            self::assertFalse($context->has('trace.batch_id'));
            self::assertSame('default', $context->get('trace.batch_id', 'default'));
            $context->set('trace.batch_id', 'batch-1');
            self::assertTrue($context->has('trace.batch_id'));
            self::assertSame('batch-1', $context->get('trace.batch_id'));

            return $app;
        });
        $container->bind(ApplicationInterface::class, $app);

        $dir = $this->tempDirectory();
        $command = new InitCommand();
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute(['path' => $dir]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertInstanceOf(ArrayContext::class, $container->get(ContextInterface::class));

        rmdir($dir);
    }

    public function testExistingContextIsNotOverwritten(): void
    {
        $existing = new ArrayContext();
        $existing->set('preset', true);

        $container = new Container();
        $container->bind(ContextInterface::class, $existing);

        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturn(false);
        $app->expects(self::once())->method('initialize')->willReturnCallback(static function () use ($app, $container, $existing): ApplicationInterface {
            self::assertSame($existing, $container->get(ContextInterface::class));

            return $app;
        });
        $container->bind(ApplicationInterface::class, $app);

        $dir = $this->tempDirectory();
        $command = new InitCommand();
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute(['path' => $dir]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertSame($existing, $container->get(ContextInterface::class));

        rmdir($dir);
    }

    public function testInitializedApplicationIsNotInitializedAgain(): void
    {
        $container = new Container();
        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturn(true);
        $app->expects(self::never())->method('initialize');

        $container->bind(ApplicationInterface::class, $app);

        $dir = $this->tempDirectory();
        $command = new InitCommand();
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute(['path' => $dir]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertDirectoryExists($dir);

        rmdir($dir);
    }

    private function tempDirectory(): string
    {
        $dir = sys_get_temp_dir() . '/larmias_migration_lifecycle_' . bin2hex(random_bytes(4));
        if (is_dir($dir)) {
            rmdir($dir);
        }

        return $dir;
    }
}
