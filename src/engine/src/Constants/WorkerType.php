<?php

declare(strict_types=1);

namespace Larmias\Engine\Constants;

class WorkerType
{
    /** @var int */
    public const TCP_SERVER = 1;

    /** @var int */
    public const UDP_SERVER = 2;

    /** @var int */
    public const HTTP_SERVER = 3;

    /** @var int */
    public const WEBSOCKET_SERVER = 4;

    /** @var int */
    public const WORKER_PROCESS = 5;

    /**
     * @param int $type
     * @return string
     */
    public static function getText(int $type): string
    {
        return match ($type) {
            self::TCP_SERVER => 'Tcp Server',
            self::UDP_SERVER => 'Udp Server',
            self::HTTP_SERVER => 'Http Server',
            self::WEBSOCKET_SERVER => 'WebSocket Server',
            self::WORKER_PROCESS => 'Worker Process',
            default => 'Unknown',
        };
    }
}