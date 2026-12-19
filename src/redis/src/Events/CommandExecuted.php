<?php

declare(strict_types=1);

namespace Larmias\Redis\Events;

class CommandExecuted
{
    /**
     * @param array<int, mixed> $args
     */
    public function __construct(public string $connection, public string $command, public array $args = [])
    {
    }
}
