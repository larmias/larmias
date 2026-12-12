<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Client\HttpClient;
use Larmias\Client\TcpClient;

/**
 * 传输层始终存活的客户端替身，用于验证等待路径上的超时。
 */
class AliveClient extends HttpClient
{
    public function getClient(): ?TcpClient
    {
        return new class extends TcpClient {
            public function isConnected(): bool
            {
                return true;
            }
        };
    }

    public function close(): bool
    {
        return true;
    }
}
