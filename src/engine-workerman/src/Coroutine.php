<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan;

use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Workerman\Coroutine as WorkermanCoroutine;
use WeakReference;
use Closure;
use Fiber as BaseFiber;

class Coroutine implements CoroutineInterface
{
    /** @var array<WeakReference> */
    protected array $map = [];

    public function create(callable $callable, ...$params): CoroutineCallableInterface
    {
        $coCallable = new class() implements CoroutineCallableInterface {

            protected ?WorkermanCoroutine\Coroutine\CoroutineInterface $co = null;

            protected ?Closure $begin = null;

            protected ?Closure $end = null;

            public function __construct()
            {
            }

            public function execute(callable $callable, ...$params): CoroutineCallableInterface
            {
                WorkermanCoroutine::create(function () use ($callable, $params) {
                    $this->co = WorkermanCoroutine::getCurrent();
                    if ($this->begin) {
                        call_user_func($this->begin, $this, $this->co->id());
                    }
                    $callable(...$params);
                });
                return $this;
            }

            public function resume(...$params): void
            {
                if ($this->co === null) {
                    return;
                }

                $this->co->resume(...$params);
            }

            public function begin(Closure $begin): self
            {
                $this->begin = $begin;

                return $this;
            }

            public function end(Closure $end): self
            {
                $this->end = $end;

                return $this;
            }

            public function getId(): int
            {
                return $this->co->id();
            }

            public function __destruct()
            {
                if ($this->end) {
                    call_user_func($this->end, $this);
                }
            }
        };

        $coCallable->begin(function (CoroutineCallableInterface $coCallable, int $id) {
            $this->map[$id] = WeakReference::create($coCallable);
        })->end(function (CoroutineCallableInterface $coCallable) {
            unset($this->map[$coCallable->getId()]);
        })->execute($callable, ...$params);

        return $coCallable;
    }

    public function id(): int
    {
        if (!WorkermanCoroutine::isCoroutine()) {
            return -1;
        }

        $co = WorkermanCoroutine::getCurrent();
        $id = $co->id();
        if (!isset($this->map[$id])) {
            $this->map[$id] = WeakReference::create($co);
        }
        return $id;
    }

    public function pid(?int $id = null): int
    {
        return 0;
    }

    public function set(array $config): void
    {
    }

    public function defer(callable $callable): void
    {
        WorkermanCoroutine::defer($callable);
    }

    public function yield(mixed $value = null): mixed
    {
        return WorkermanCoroutine::suspend($value);
    }

    public function resume(int $id, mixed ...$params): mixed
    {
        if (!isset($this->map[$id])) {
            return null;
        }
        /** @var WorkermanCoroutine\Coroutine\CoroutineInterface|null $co */
        $co = $this->map[$id]->get();
        return $co?->resume(...$params);
    }

    public function isCoroutine(): bool
    {
        return WorkermanCoroutine::isCoroutine();
    }

    public function isFiber(): bool
    {
        return BaseFiber::getCurrent() !== null;
    }

    public function isTrueAsync(): bool
    {
        return $this->isCoroutine() && ! $this->isFiber();
    }
}