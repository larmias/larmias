<?php

declare(strict_types=1);

/**
 * 本地测试用“推送 + 响应”服务：收到一帧 req-X 后，先回 push:req-X，再回 resp:req-X。
 * 用于验证客户端 recv() 的匹配器不会把推送帧误当响应。
 */
$port = (int) ($argv[1] ?? 2000);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}

stream_set_blocking($server, false);
$clients = [];
echo "correlate server listening on 127.0.0.1:{$port}\n";

while (true) {
    $read = array_merge([$server], array_column($clients, 'socket'));
    $write = null;
    $except = null;
    if (stream_select($read, $write, $except, 0, 100000) === false) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $conn = @stream_socket_accept($server, 0);
            if ($conn !== false) {
                stream_set_blocking($conn, false);
                $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'time' => microtime(true)];
            }
            continue;
        }

        $id = (int) $stream;
        $chunk = @fread($stream, 65535);
        if ($chunk === false || $chunk === '') {
            fclose($clients[$id]['socket']);
            unset($clients[$id]);
            continue;
        }

        $clients[$id]['buffer'] .= $chunk;
        $clients[$id]['time'] = microtime(true);

        while (strlen($clients[$id]['buffer']) >= 4) {
            $length = unpack('N', substr($clients[$id]['buffer'], 0, 4))[1];
            if ($length < 4 || strlen($clients[$id]['buffer']) < $length) {
                break;
            }
            $payload = substr($clients[$id]['buffer'], 4, $length - 4);
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $length);

            foreach (['push:', 'resp:'] as $prefix) {
                $frame = $prefix . $payload;
                fwrite($stream, pack('N', 4 + strlen($frame)) . $frame);
            }
            usleep(20000);
        }
    }

    // 空闲连接关闭，避免测试进程残留
    $now = microtime(true);
    foreach ($clients as $id => $client) {
        if ($now - $client['time'] > 3.0) {
            fclose($client['socket']);
            unset($clients[$id]);
        }
    }
}
