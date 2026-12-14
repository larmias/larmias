<?php

declare(strict_types=1);

namespace Larmias\Contracts\Concurrent;

use Larmias\Contracts\Coroutine\ChannelInterface;

interface ConcurrentInterface
{
    public function create(callable $callable): void;

    public function limit(): int;

    public function length(): int;

    public function getChannel(): ChannelInterface;
}
