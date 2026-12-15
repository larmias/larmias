<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\WebSocketServer\Contracts\HandlerInterface;
use Throwable;

class RecordingHandler implements HandlerInterface
{
    public int $openCount = 0;

    public int $messageCount = 0;

    public int $closeCount = 0;

    public int $closeCalls = 0;

    public bool $closed = false;

    public ?Throwable $throwOnOpen = null;

    public ?Throwable $throwOnClose = null;

    public function __construct(protected int $id)
    {
    }

    public function onOpen(): void
    {
        ++$this->openCount;
        if ($this->throwOnOpen !== null) {
            throw $this->throwOnOpen;
        }
    }

    public function onMessage(FrameInterface $frame): void
    {
        ++$this->messageCount;
    }

    public function onClose(): void
    {
        ++$this->closeCount;
        if ($this->throwOnClose !== null) {
            throw $this->throwOnClose;
        }
    }

    public function close(): bool
    {
        ++$this->closeCalls;
        $this->closed = true;
        return true;
    }
}
