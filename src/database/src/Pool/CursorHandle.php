<?php

declare(strict_types=1);

namespace Larmias\Database\Pool;

use Closure;
use Generator;
use Larmias\Database\Connections\Connection;
use RuntimeException;
use Throwable;
use WeakReference;

final class CursorHandle
{
    /** @var null|WeakReference<Generator> */
    private ?WeakReference $generator = null;

    private ?Connection $connection = null;

    private ?Closure $onFinish = null;

    private bool $inTransaction = false;

    private bool $released = false;

    private bool $finished = false;

    public function setGenerator(Generator $generator): void
    {
        $this->generator = WeakReference::create($generator);
    }

    public function bind(Connection $connection, bool $inTransaction, Closure $onFinish): void
    {
        $this->connection = $connection;
        $this->inTransaction = $inTransaction;
        $this->onFinish = $onFinish;
    }

    public function isInTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function finish(): void
    {
        if ($this->finished) {
            return;
        }
        $this->finished = true;
        if ($this->onFinish !== null) {
            ($this->onFinish)();
        }
        if (! $this->inTransaction && ! $this->released) {
            $this->released = true;
            $this->connection?->release();
        }
    }

    public function close(): void
    {
        if ($this->finished) {
            return;
        }
        $generator = $this->generator?->get();
        if ($generator instanceof Generator) {
            try {
                $generator->throw(new RuntimeException('Database cursor closed'));
            } catch (Throwable) {
            }
        }
        $this->finish();
    }
}
