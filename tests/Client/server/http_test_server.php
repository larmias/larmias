<?php

declare(strict_types=1);

/** 本地 HTTP 测试服务：php http_test_server.php <port> */
$port = (int) ($argv[1] ?? 18080);
$server = stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
stream_set_blocking($server, false);

$clients = [];
echo "ready\n";
fflush(STDOUT);

function sendAll($stream, string $data): void
{
    while ($data !== '') {
        $written = fwrite($stream, $data);
        if ($written === false || $written === 0) {
            break;
        }
        $data = substr($data, $written);
    }
}

function response(string $body, int $status = 200, string $reason = 'OK', array $headers = []): string
{
    $head = "HTTP/1.1 {$status} {$reason}\r\n";
    foreach ($headers as $name => $value) {
        $head .= "{$name}: {$value}\r\n";
    }
    return $head . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body;
}

while (true) {
    $read = array_merge([$server], array_column($clients, 'socket'));
    $write = null;
    $except = null;
    if (stream_select($read, $write, $except, 0, 100000) <= 0) {
        continue;
    }

    foreach ($read as $stream) {
        if ($stream === $server) {
            $conn = @stream_socket_accept($server, 0);
            if ($conn !== false) {
                stream_set_blocking($conn, false);
                $clients[(int) $conn] = ['socket' => $conn, 'buffer' => '', 'request' => null];
            }
            continue;
        }

        $id = (int) $stream;
        $chunk = fread($stream, 65535);
        if ($chunk === false || ($chunk === '' && feof($stream))) {
            fclose($clients[$id]['socket']);
            unset($clients[$id]);
            continue;
        }
        if ($chunk === '') {
            continue;
        }

        $clients[$id]['buffer'] .= $chunk;
        $buffer = &$clients[$id]['buffer'];

        if ($clients[$id]['request'] === null) {
            $position = strpos($buffer, "\r\n\r\n");
            if ($position === false) {
                unset($buffer);
                continue;
            }
            $header = substr($buffer, 0, $position);
            $lines = explode("\r\n", $header);
            [$method, $target] = array_pad(explode(' ', array_shift($lines), 3), 2, '');
            $headers = [];
            foreach ($lines as $line) {
                if (str_contains($line, ':')) {
                    [$name, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($name))] = trim($value);
                }
            }
            $buffer = substr($buffer, $position + 4);
            $clients[$id]['request'] = [
                'method' => $method,
                'target' => $target,
                'headers' => $headers,
                'body' => '',
            ];
        }

        $request = &$clients[$id]['request'];
        $length = (int) ($request['headers']['content-length'] ?? 0);
        if (strlen($buffer) < $length) {
            unset($buffer, $request);
            continue;
        }
        $request['body'] = substr($buffer, 0, $length);
        $buffer = substr($buffer, $length);
        $path = parse_url($request['target'], PHP_URL_PATH) ?: '/';

        if ($path === '/sse') {
            sendAll($stream, "HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nCache-Control: no-cache\r\nConnection: keep-alive\r\n\r\n");
            usleep(100000);
            $events = '';
            for ($i = 1; $i <= 3; ++$i) {
                $events .= "id: {$i}\nevent: message\ndata: hello-{$i}\n\n";
            }
            sendAll($stream, $events);
            usleep(100000);
            fclose($stream);
            unset($clients[$id]);
            continue;
        }

        if ($path === '/chunked') {
            sendAll($stream, "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\nConnection: close\r\n\r\n");
            foreach (['chunk-1', 'chunk-2'] as $part) {
                sendAll($stream, dechex(strlen($part)) . "\r\n" . $part . "\r\n");
                usleep(20000);
            }
            sendAll($stream, "0\r\nX-Count: 2\r\n\r\n");
            fclose($stream);
            unset($clients[$id]);
            continue;
        }

        if ($path === '/raw') {
            sendAll($stream, response($request['body'], 200, 'OK', ['X-Method' => $request['method'], 'X-Target' => $request['target']]));
        } elseif ($path === '/move') {
            sendAll($stream, response('', (int) ($request['headers']['x-code'] ?? 302), 'Redirect', ['Location' => '/raw?from=server']));
        } elseif ($path === '/close-body') {
            sendAll($stream, "HTTP/1.1 103 Early Hints\r\n\r\nHTTP/1.0 200 OK\r\n\r\n");
            usleep(50000);
            sendAll($stream, 'hello');
        } elseif ($path === '/slow') {
            sendAll($stream, "HTTP/1.0 200 OK\r\n\r\npartial");
            usleep(200000);
        } elseif ($path === '/trickle') {
            sendAll($stream, "HTTP/1.1 200 OK\r\nContent-Length: 8\r\n\r\n");
            for ($i = 0; $i < 8; ++$i) {
                if (@fwrite($stream, 'a') !== 1) {
                    break;
                }
                usleep(20000);
            }
        } elseif ($path === '/truncated') {
            sendAll($stream, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\n\r\nhi");
        } elseif ($path === '/query') {
            parse_str((string) parse_url($request['target'], PHP_URL_QUERY), $query);
            $body = json_encode($query);
            sendAll($stream, response($body, 200, 'OK', ['Content-Type' => 'application/json']));
        } elseif ($path === '/echo') {
            sendAll($stream, response($request['body'], 200, 'OK', ['Content-Type' => 'text/plain']));
        } elseif ($path === '/json') {
            sendAll($stream, response($request['body'], 200, 'OK', ['Content-Type' => 'application/json']));
        } elseif ($path === '/head') {
            sendAll($stream, "HTTP/1.1 200 OK\r\nContent-Length: 5\r\nContent-Type: text/plain\r\nConnection: close\r\n\r\n");
        } elseif ($path === '/redirect') {
            sendAll($stream, response('', 302, 'Found', ['Location' => '/target']));
        } elseif ($path === '/stream-cookie-redirect') {
            sendAll($stream, "HTTP/1.1 302 Found\r\nLocation: /stream-cookie-final\r\nSet-Cookie: sid=stream; Path=/\r\nContent-Length: 3\r\nConnection: close\r\n\r\nBAD");
        } elseif ($path === '/stream-cookie-final') {
            $cookie = $request['headers']['cookie'] ?? 'missing';
            sendAll($stream, response("data: {$cookie}\n\n", 200, 'OK', ['Content-Type' => 'text/event-stream']));
        } elseif ($path === '/cookie-redirect') {
            sendAll($stream, response('', 302, 'Found', ['Location' => '/cookie-target', 'Set-Cookie' => 'sid=normal; Path=/']));
        } elseif ($path === '/cookie-target') {
            sendAll($stream, response($request['headers']['cookie'] ?? 'missing', 200, 'OK', ['Content-Type' => 'text/plain']));
        } elseif ($path === '/target') {
            sendAll($stream, response('redirected'));
        } elseif ($path === '/download') {
            $data = base64_decode('AAECAwQFBgcICQ==');
            sendAll($stream, response($data, 200, 'OK', ['Content-Type' => 'application/octet-stream']));
        } elseif ($path === '/upload') {
            $body = $request['body'];
            $contentType = $request['headers']['content-type'] ?? '';
            preg_match('/boundary=(.+)$/', $contentType, $matches);
            $boundary = $matches[1] ?? '';
            $parts = array_values(array_filter(explode('--' . $boundary, $body), fn ($part) => $part !== '' && $part !== "--\r\n"));
            $fields = [];
            $files = [];
            foreach ($parts as $part) {
                if (! preg_match('/name="([^"]+)"(?:; filename="([^"]+)")?/', $part, $found)) {
                    continue;
                }
                $content = substr($part, strpos($part, "\r\n\r\n") + 4);
                $content = rtrim($content, "\r\n");
                if (isset($found[2]) && $found[2] !== '') {
                    $files[$found[1]] = ['name' => $found[2], 'size' => strlen($content), 'content' => $content];
                } else {
                    $fields[$found[1]] = $content;
                }
            }
            sendAll($stream, response(json_encode(['fields' => $fields, 'files' => $files]), 200, 'OK', ['Content-Type' => 'application/json']));
        } else {
            sendAll($stream, response('not found', 404, 'Not Found'));
        }

        fclose($stream);
        unset($clients[$id], $buffer, $request);
    }
}
