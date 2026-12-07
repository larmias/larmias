<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Contracts;

use Larmias\Contracts\WebSocket\FrameInterface;

interface HandlerInterface
{
    public function onOpen(): void;

    public function onMessage(FrameInterface $frame): void;

    public function onClose(): void;

    public function close(): bool;
}