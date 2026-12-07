<?php

declare(strict_types=1);

use Larmias\Client\WebSocket\Frame;
use Swoole\WebSocket\Server;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$port = (int)($argv[1] ?? 9502);

$server = new Server('127.0.0.1', $port);
$server->set([
    'worker_num' => 1,
    'log_level' => SWOOLE_LOG_ERROR,
]);

$server->on('open', function (): void {
});

$server->on('message', function (Server $server, $frame) use ($port): void {
    $data = $frame->data;
    if ($frame->opcode === WEBSOCKET_OPCODE_BINARY) {
        $server->push($frame->fd, $data, WEBSOCKET_OPCODE_BINARY);
    } elseif ($frame->opcode === WEBSOCKET_OPCODE_PING) {
        $server->push($frame->fd, $data, WEBSOCKET_OPCODE_PONG);
    } else {
        $server->push($frame->fd, $data, WEBSOCKET_OPCODE_TEXT);
    }
});

$server->on('close', function (): void {
});

$server->start();
