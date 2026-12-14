<?php

declare(strict_types=1);

namespace Larmias\Engine\Swoole\Client;

use Larmias\Contracts\Client\ClientFactoryInterface;
use Larmias\Contracts\Client\ClientInterface;
use RuntimeException;
use function sprintf;

class ClientFactory implements ClientFactoryInterface
{
    public function dialTcp(string $host, int $port, float $timeout = 0): ClientInterface
    {
        $client = new TcpClient();

        if (!$client->connect($host, $port, $timeout)) {
            throw new RuntimeException(sprintf('connect %s:%d failed', $host, $port));
        }

        return $client;
    }
}