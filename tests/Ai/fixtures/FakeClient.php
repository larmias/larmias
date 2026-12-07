<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Client\HttpClient;
use Larmias\Client\TcpClient;

/**
 * 传输层永不可用的客户端替身，流在数据读尽后即判定结束。
 */
class FakeClient extends HttpClient
{
    public function getClient(): ?TcpClient
    {
        return null;
    }

    public function close(): bool
    {
        return true;
    }
}
