<?php

declare(strict_types=1);

[$script, $port, $certificate] = $argv;
$context = stream_context_create(['ssl' => ['local_cert' => $certificate]]);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $context);
if (! $server) {
    throw new RuntimeException($errstr, $errno);
}
while ($peer = stream_socket_accept($server, -1)) {
    stream_set_timeout($peer, 2);
    if (@stream_socket_enable_crypto($peer, true, STREAM_CRYPTO_METHOD_TLS_SERVER)) {
        $headers = '';
        while (($line = fgets($peer)) !== false && trim($line) !== '') {
            $headers .= $line;
        }
        if (preg_match('/^Sec-WebSocket-Key: (.+)$/mi', $headers, $matches)) {
            $accept = base64_encode(sha1(trim($matches[1]) . '258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true));
            fwrite($peer, "HTTP/1.1 101 Switching Protocols\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nSec-WebSocket-Accept: {$accept}\r\n\r\n");
            fread($peer, 128);
        } else {
            fwrite($peer, "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nok");
        }
    }
    fclose($peer);
}
