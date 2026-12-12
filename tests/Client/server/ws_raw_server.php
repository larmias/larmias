<?php

declare(strict_types=1);

use Larmias\Client\WebSocket\Frame;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * 最小 WebSocket 服务端：故意把握手响应和第一个数据帧放在同一个 TCP 写操作中，
 * 用于验证客户端不会丢弃握手响应后面的剩余字节。
 */
$port = (int) ($argv[1] ?? 9503);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);

$clients = [];
echo "ready\n";

while (true) {
    $read = array_merge([$server], array_column($clients, 'socket'));
    $write = null;
    $except = null;
    if (stream_select($read, $write, $except, 0, 200000) <= 0) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $conn = @stream_socket_accept($server, 0);
            if ($conn !== false) {
                stream_set_blocking($conn, false);
                $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'sent' => false];
            }
            continue;
        }

        $id = (int) $stream;
        $chunk = @fread($stream, 8192);
        if ($chunk === false || $chunk === '') {
            fclose($clients[$id]['socket']);
            unset($clients[$id]);
            continue;
        }

        $clients[$id]['buffer'] .= $chunk;
        if ($clients[$id]['sent'] || ! str_contains($clients[$id]['buffer'], "\r\n\r\n")) {
            continue;
        }

        $request = $clients[$id]['buffer'];
        if (! preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $request, $matches)) {
            fclose($clients[$id]['socket']);
            unset($clients[$id]);
            continue;
        }

        $accept = base64_encode(sha1($matches[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
        $response = "HTTP/1.1 101 Switching Protocols\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Accept: {$accept}\r\n\r\n";

        if (str_starts_with($request, 'GET /drop')) {
            fwrite($stream, $response);
            fclose($stream);
            unset($clients[$id]);
            continue;
        }
        if (str_starts_with($request, 'GET /reject')) {
            fwrite($stream, "HTTP/1.1 403 Forbidden\r\n\r\n");
            fclose($stream);
            unset($clients[$id]);
            continue;
        }
        $frame = Frame::text('early', true, false)->encode();
        $split = str_starts_with($request, 'GET /first-byte') ? 1 : strlen($frame);
        if (str_starts_with($request, 'GET /frame-header')) {
            $split = 2;
        }
        fwrite($stream, $response . substr($frame, 0, $split));
        if ($split < strlen($frame)) {
            usleep(30000);
            fwrite($stream, substr($frame, $split));
        }
        $clients[$id]['sent'] = true;
        $clients[$id]['buffer'] = '';
    }
}
