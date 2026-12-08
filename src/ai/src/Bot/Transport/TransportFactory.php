<?php

declare(strict_types=1);

namespace Larmias\Ai\Bot\Transport;

use Larmias\Ai\Bot\Contracts\TransportFactoryInterface;
use Larmias\Ai\Bot\Contracts\TransportInterface;
use Larmias\Ai\Bot\Protocol;

use function is_array;

/**
 * 默认传输工厂：创建企业微信智能机器人长连接通道。
 */
class TransportFactory implements TransportFactoryInterface
{
    public function make(array $config = []): TransportInterface
    {
        $url = (string) ($config['ws_url'] ?? Protocol::WS_URL);
        $options = is_array($config['transport'] ?? null) ? $config['transport'] : [];

        return new WebSocketTransport($url, $options);
    }
}
