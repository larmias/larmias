<?php

declare(strict_types=1);

namespace LarmiasTest\Framework;

use Larmias\Context\ArrayContext;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Contracts\ContextInterface;
use Larmias\Di\Container;
use Larmias\Framework\Commands\Command;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CommandTest extends TestCase
{
    public function testNonEngineCommandInitializesApplicationBeforeHandle(): void
    {
        $container = new Container();
        $state = new stdClass();
        $state->initialized = false;

        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturnCallback(static function () use ($state): bool {
            return $state->initialized;
        });
        $app->expects(self::once())->method('initialize')->willReturnCallback(static function () use ($app, $state): ApplicationInterface {
            $state->initialized = true;

            return $app;
        });

        $command = $this->makeCommand($app);
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute([]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertTrue($state->initialized);
        self::assertStringContainsString('handled', $tester->getDisplay());
        self::assertInstanceOf(ArrayContext::class, $container->get(ContextInterface::class));
    }

    public function testNonEngineCommandSkipsInitializationWhenAlreadyInitialized(): void
    {
        $container = new Container();
        $state = new stdClass();
        $state->initialized = true;

        $app = $this->createMock(ApplicationInterface::class);
        $app->method('getContainer')->willReturn($container);
        $app->method('isInitialize')->willReturnCallback(static function () use ($state): bool {
            return $state->initialized;
        });
        $app->expects(self::never())->method('initialize');

        $command = $this->makeCommand($app);
        $command->setContainer($container);

        $tester = new CommandTester($command);
        $code = $tester->execute([]);

        self::assertSame(0, $code, $tester->getDisplay());
        self::assertStringContainsString('handled', $tester->getDisplay());
    }

    private function makeCommand(ApplicationInterface $app): Command
    {
        return new class($app) extends Command {
            protected bool $inEngineContainer = false;

            protected string $name = 'test:non-engine';

            public function handle(): void
            {
                $this->output->writeln('handled');
            }
        };
    }
}
