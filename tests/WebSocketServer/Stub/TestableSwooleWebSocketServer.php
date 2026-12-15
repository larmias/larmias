<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Engine\Swoole\WebSocket\Server;

class TestableSwooleWebSocketServer extends Server
{
    public function initWaiterForTest(): void
    {
        $this->initWaiter(5);
    }

    public function runLifecycleForTest(callable $callback): void
    {
        $this->runLifecycle($callback);
    }
}
