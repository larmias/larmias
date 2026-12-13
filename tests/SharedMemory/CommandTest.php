<?php

declare(strict_types=1);

namespace LarmiasTest\SharedMemory;

use Larmias\Contracts\ContainerInterface;
use Larmias\SharedMemory\Command\Command;
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Message\Command as MessageCommand;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CommandTest extends TestCase
{
    public function testCallAllowsWhitelistedAction(): void
    {
        $this->assertSame('ok', $this->makeCommand('demo:demo')->call());
    }

    public function testCallAllowsHandle(): void
    {
        $this->assertSame('ok', $this->makeCommand('demo:handle')->call());
    }

    public function testCallRejectsBaseMethod(): void
    {
        $this->expectException(CommandException::class);
        $this->makeCommand('demo:call')->call();
    }

    public function testCallRejectsUnknownAction(): void
    {
        $this->expectException(CommandException::class);
        $this->makeCommand('demo:missing')->call();
    }

    private function makeCommand(string $name): Command
    {
        $container = $this->createMock(ContainerInterface::class);

        return new class($container, new MessageCommand($name)) extends Command {
            protected array $actions = ['demo'];

            public function demo(): string
            {
                return 'ok';
            }
        };
    }
}
