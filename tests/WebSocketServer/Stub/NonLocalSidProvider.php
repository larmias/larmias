<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\WebSocketServer\Contracts\SidProviderInterface;

class NonLocalSidProvider implements SidProviderInterface
{
    public function getSid(int $id): string
    {
        return 'w0-' . $id;
    }

    public function getId(string $sid): int
    {
        return (int) $sid;
    }

    public function isLocal(): bool
    {
        return false;
    }
}
