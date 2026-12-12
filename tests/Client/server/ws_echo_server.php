<?php

declare(strict_types=1);

use Larmias\Client\WebSocket\Frame;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

/**
 * 基于原生 socket 的 WebSocket echo 服务：握手后按帧回显文本/二进制，
 * ping 回 pong，收到 close 帧回显 close 并断开。
 * 不依赖 Swoole\Server，普通 PHP 即可运行，便于在 --engine=swoole 下由测试进程拉起。
 */
$port = (int) ($argv[1] ?? 9502);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);

/**
 * 返回缓冲区中一个完整 WebSocket 帧的字节数，数据不足时返回 null。
 */
$frameLength = static function (string $buffer): ?int {
    if (strlen($buffer) < 2) {
        return null;
    }
    $length = ord($buffer[1]) & 0x7F;
    $offset = 2;
    if ($length === 126) {
        if (strlen($buffer) < 4) {
            return null;
        }
        $length = unpack('n', substr($buffer, 2, 2))[1];
        $offset = 4;
    } elseif ($length === 127) {
        if (strlen($buffer) < 10) {
            return null;
        }
        $length = unpack('J', substr($buffer, 2, 8))[1];
        $offset = 10;
    }
    if ((ord($buffer[1]) & 0x80) !== 0) {
        $offset += 4;
    }
    return $offset + $length;
};

/** @var array<int, array{socket: resource, buffer: string, handshake: bool}> $clients */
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
                $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'handshake' => false];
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

        if (! $clients[$id]['handshake']) {
            $buffer = $clients[$id]['buffer'];
            $end = strpos($buffer, "\r\n\r\n");
            if ($end === false) {
                continue;
            }
            if (! preg_match('/Sec-WebSocket-Key:\s*(\S+)/i', $buffer, $matches)) {
                fclose($clients[$id]['socket']);
                unset($clients[$id]);
                continue;
            }
            $accept = base64_encode(sha1($matches[1] . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($stream, "HTTP/1.1 101 Switching Protocols\r\n"
                . "Upgrade: websocket\r\n"
                . "Connection: Upgrade\r\n"
                . "Sec-WebSocket-Accept: {$accept}\r\n\r\n");
            $clients[$id]['handshake'] = true;
            $clients[$id]['buffer'] = substr($buffer, $end + 4);
        }

        while ($clients[$id]['buffer'] !== '') {
            $buffer = $clients[$id]['buffer'];
            $length = $frameLength($buffer);
            if ($length === null || strlen($buffer) < $length) {
                break;
            }
            $frame = Frame::decode(substr($buffer, 0, $length));
            $clients[$id]['buffer'] = substr($buffer, $length);

            if ($frame->isClose()) {
                fwrite($stream, Frame::close(1000, '', false)->encode());
                fclose($stream);
                unset($clients[$id]);
                break;
            }
            if ($frame->isPing()) {
                fwrite($stream, Frame::pong($frame->getPayload(), false)->encode());
                continue;
            }
            if ($frame->isBinary()) {
                fwrite($stream, Frame::binary($frame->getPayload(), true, false)->encode());
            } else {
                fwrite($stream, Frame::text($frame->getPayload(), true, false)->encode());
            }
        }
    }
}
