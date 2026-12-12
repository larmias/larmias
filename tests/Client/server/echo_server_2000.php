<?php

declare(strict_types=1);

/** 本地测试用 echo 服务：同时支持裸数据与 4 字节长度前缀帧 */
$port = (int) ($argv[1] ?? 2000);
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}

stream_set_blocking($server, false);
$clients = [];
echo "echo server listening on 127.0.0.1:{$port}\n";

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
                $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'mode' => null, 'time' => microtime(true)];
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
        $client = &$clients[$id];

        if ($client['mode'] === null && strlen($client['buffer']) >= 4) {
            $length = unpack('N', substr($client['buffer'], 0, 4))[1];
            $client['mode'] = ($length >= 5 && $length <= 65535) ? 'frame' : 'raw';
        }

        if ($client['mode'] === 'raw') {
            fwrite($stream, $client['buffer']);
            $client['buffer'] = '';
        } elseif ($client['mode'] === 'frame') {
            while (strlen($client['buffer']) >= 4) {
                $length = unpack('N', substr($client['buffer'], 0, 4))[1];
                if ($length < 4 || $length > 65535 || strlen($client['buffer']) < $length) {
                    break;
                }
                $frame = substr($client['buffer'], 0, $length);
                $client['buffer'] = substr($client['buffer'], $length);
                fwrite($stream, $frame);
            }
        }
        unset($client);
    }

    // 空闲连接直接关闭，避免无数据读取的测试一直阻塞
    $now = microtime(true);
    foreach ($clients as $id => $client) {
        if ($now - $client['time'] > 0.5) {
            fclose($client['socket']);
            unset($clients[$id]);
        }
    }
}
