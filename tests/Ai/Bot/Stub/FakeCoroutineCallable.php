<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Bot\Stub;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;

class FakeCoroutineCallable implements CoroutineCallableInterface
{
    public function execute(callable $callable, ...$params): CoroutineCallableInterface
    {
        $callable(...$params);

        return $this;
    }

    public function getId(): int
    {
        return 1;
    }
}
