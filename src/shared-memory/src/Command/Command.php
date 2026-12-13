<?php

declare(strict_types=1);

namespace Larmias\SharedMemory\Command;

use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Tcp\ConnectionInterface;
use Larmias\SharedMemory\Context;
use Larmias\SharedMemory\Exceptions\CommandException;
use Larmias\SharedMemory\Message\Command as MessageCommand;
use Throwable;
use function call_user_func_array;
use function explode;
use function in_array;
use function sprintf;
use function str_contains;

class Command
{
    /**
     * 允许远程调用的动作（handle 始终允许）
     * @var string[]
     */
    protected array $actions = [];

    /**
     * @param ContainerInterface $container
     * @param MessageCommand $command
     */
    public function __construct(protected ContainerInterface $container, protected MessageCommand $command)
    {
        if (method_exists($this, 'initialize')) {
            $this->container->invoke([$this, 'initialize']);
        }
    }

    /**
     * @return string
     */
    public function handle(): string
    {
        return 'ok';
    }

    /**
     * @return mixed
     */
    public function call(): mixed
    {
        $method = str_contains($this->command->name, ':') ? explode(':', $this->command->name)[1] : 'handle';
        if ($method !== 'handle' && !in_array($method, $this->actions, true)) {
            throw new CommandException(sprintf('Command action does not exist: %s', $this->command->name));
        }
        return call_user_func_array([$this, $method], $this->command->args);
    }

    /**
     * @return ConnectionInterface
     * @throws Throwable
     */
    public function getConnection(): ConnectionInterface
    {
        return Context::getConnection();
    }
}