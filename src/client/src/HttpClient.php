<?php

declare(strict_types=1);

namespace Larmias\Client;

use Closure;
use InvalidArgumentException;
use Larmias\Client\Http\Protocol;
use Larmias\Client\Http\Response;
use Larmias\Client\Http\StreamParser;
use Larmias\Contracts\ProtocolInterface;
use Larmias\Support\ProtocolHandler;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class HttpClient
{
    protected array $options = [
        'host' => '127.0.0.1',
        'port' => 80,
        'timeout' => 3,
        'method' => 'GET',
        'version' => '1.1',
        'headers' => [],
        'body' => '',
        'query' => [],
        'json' => null,
        'auth' => null,
        'ssl' => false,
        'protocol' => Protocol::class,
        'allow_redirects' => false,
        'max_redirects' => 5,
        'stream' => false,
        'stream_callback' => null,
        'async' => false,
    ];

    protected ?TcpClient $client = null;

    /** @var array<int, TcpClient> Ordinary requests currently in flight. */
    private array $requests = [];

    protected ?StreamParser $streamParser = null;

    protected ?Closure $streamCallback = null;

    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * 发起 HTTP 请求
     * @throws Throwable
     */
    public function request(string $url, array $options = []): ResponseInterface
    {
        $options = array_merge($this->options, $options);
        $parsedUrl = parse_url($url);
        if ($parsedUrl === false || !isset($parsedUrl['host'])) {
            throw new InvalidArgumentException('Invalid URL: ' . $url);
        }

        $scheme = strtolower($parsedUrl['scheme'] ?? 'http');
        $host = (string)$parsedUrl['host'];
        $defaultPort = $scheme === 'https' ? 443 : 80;
        $port = (int)($parsedUrl['port'] ?? $defaultPort);
        $path = $parsedUrl['path'] ?? '/';

        $query = $this->mergeQuery($parsedUrl['query'] ?? '', (array)$options['query']);
        if ($query !== '' || isset($parsedUrl['query'])) {
            $path .= '?' . $query;
        }

        $method = strtoupper((string)($options['method'] ?? 'GET'));
        $headers = (array)($options['headers'] ?? []);
        $body = $options['body'] ?? '';

        // json 为 null 表示未使用；空数组也应序列化为 []，不能被当成"没有 body"
        if ($options['json'] !== null) {
            $json = json_encode($options['json']);
            if ($json === false) {
                throw new InvalidArgumentException('Failed to encode JSON body: ' . json_last_error_msg());
            }
            $body = $json;
            $this->setHeader($headers, 'Content-Type', 'application/json');
        } elseif (is_array($body)) {
            $body = http_build_query($body);
            $this->setHeader($headers, 'Content-Type', 'application/x-www-form-urlencoded');
        } elseif (
            is_string($body)
            && $body !== ''
            && in_array($method, ['POST', 'PUT', 'PATCH'], true)
            && !$this->hasHeader($headers, 'Content-Type')
        ) {
            // 保持与旧版本一致：表单类方法的字符串 body 默认按 urlencoded 处理
            $this->setHeader($headers, 'Content-Type', 'application/x-www-form-urlencoded');
        }

        if (!empty($options['auth']) && is_array($options['auth'])) {
            [$username, $password] = array_values($options['auth']) + ['', ''];
            $this->setHeader($headers, 'Authorization', 'Basic ' . base64_encode($username . ':' . $password));
        }

        // 只有端口与 scheme 的默认端口一致时才省略，http://host:443 需要保留端口
        if (!$this->hasHeader($headers, 'Host')) {
            $this->setHeader($headers, 'Host', $host . ($port === $defaultPort ? '' : ':' . $port));
        }

        $stream = (bool)$options['stream'];
        $timeout = (float)($options['timeout'] ?? 3);
        $asyncRead = !$stream && Runtime::getEventLoop() !== null && Runtime::isCo()
            && ($timeout <= 0 || Runtime::getTimer() !== null);
        if ($options['async'] && !$stream && !$asyncRead) {
            throw new InvalidArgumentException('Async requests require a coroutine runtime or stream mode.');
        }

        if ($stream) {
            $this->setHeader($headers, 'Connection', 'keep-alive');
            $this->setHeader($headers, 'Accept', 'text/event-stream');
            $this->setHeader($headers, 'Cache-Control', 'no-cache');
        } else {
            // 本客户端不复用连接，非流式请求统一使用 close 语义
            $this->setHeader($headers, 'Connection', 'close');
        }

        if (!empty($options['multipart'])) {
            $boundary = '----' . bin2hex(random_bytes(16));
            $body = $this->buildMultipartBody(
                (array)($options['multipart']['files'] ?? []),
                (array)($options['multipart']['form_data'] ?? []),
                $boundary
            );
            $this->setHeader($headers, 'Content-Type', 'multipart/form-data; boundary=' . $boundary);
            $this->setHeader($headers, 'Content-Length', (string)strlen($body));
        } elseif (
            is_string($body)
            && !$this->hasHeader($headers, 'Content-Length')
            && ($body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true))
        ) {
            $this->setHeader($headers, 'Content-Length', (string)strlen($body));
        }

        $version = (string)($options['version'] ?? '1.1');
        $request = $this->buildRequest($method, $path, $headers, (string)$body, $version);
        $isHead = $method === 'HEAD';
        $this->closeStream();

        $defaultProtocol = $isHead || ($options['protocol'] ?? Protocol::class) === Protocol::class;
        $tcpOptions = [
            'host' => $host,
            'port' => $port,
            'timeout' => $options['connect_timeout'] ?? $timeout,
            'send_timeout' => $timeout,
            'recv_timeout' => $timeout,
            // 同步读需要 socket 级超时，否则 fread 可能永久阻塞
            'rw_timeout' => $timeout,
            'async' => $stream,
            'ssl' => $scheme === 'https',
        ];

        if ($stream && Runtime::getEventLoop() === null) {
            throw new RuntimeException('Stream request requires an event loop');
        }

        $client = new TcpClient($tcpOptions);
        if ($scheme === 'https') {
            $ssl = is_array($options['ssl']) ? $options['ssl'] : [];
            $client->getSocket()->setOptions([
                'context' => [
                    'ssl' => array_merge([
                        'verify_peer' => true,
                        'verify_peer_name' => true,
                    ], $ssl),
                ],
            ]);
        }

        if ($stream) {
            $this->client = $client;
            try {
                $client->connect();
                if ($this->client !== $client) {
                    throw new RuntimeException('HTTP stream closed');
                }
                $this->initStream($options);
                $client->send($request);
                return new Response(200, [], '');
            } catch (Throwable $e) {
                if ($this->client === $client) {
                    $this->closeStream();
                } else {
                    $client->destroy();
                }
                throw $e;
            }
        }

        $id = spl_object_id($client);
        $this->requests[$id] = $client;
        try {
            $client->connect();
            $custom = $defaultProtocol ? null : new $options['protocol']();
            if (!isset($this->requests[$id]) || !$client->send($custom ? $custom->pack($request) : $request)) {
                throw new RuntimeException('HTTP request send failed');
            }
            if ($asyncRead) {
                $client->setOptions(['async' => true, 'buffered_recv' => true]);
            }
            $response = $this->readResponse($client, $asyncRead, $isHead, $timeout, $custom);
        } finally {
            unset($this->requests[$id]);
            $client->destroy();
        }

        if (!$response instanceof ResponseInterface) {
            throw new RuntimeException('Failed to get valid HTTP response');
        }

        return $this->handleRedirects($response, $url, $options);
    }

    public function get(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'GET']));
    }

    public function post(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'POST']));
    }

    public function put(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'PUT']));
    }

    public function delete(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'DELETE']));
    }

    public function patch(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'PATCH']));
    }

    public function head(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'HEAD']));
    }

    public function options(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'OPTIONS']));
    }

    public function json(string $url, array $data, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, [
            'method' => 'POST',
            'json' => $data,
        ]));
    }

    /**
     * 上传文件（multipart/form-data）
     */
    public function upload(string $url, array $files, array $options = []): ResponseInterface
    {
        $options['multipart'] = [
            'files' => $files,
            'form_data' => (array)($options['form_data'] ?? []),
        ];
        unset($options['form_data'], $options['json']);
        return $this->request($url, array_merge($options, ['method' => 'POST']));
    }

    /**
     * 下载文件到本地路径
     */
    public function download(string $url, string $savePath, array $options = []): ResponseInterface
    {
        $response = $this->request($url, $options);
        $body = (string)$response->getBody();
        if ($body !== '') {
            $directory = dirname($savePath);
            if (!is_dir($directory) && !mkdir($directory, 0777, true)) {
                throw new RuntimeException('Failed to create directory: ' . $directory);
            }
            if (file_put_contents($savePath, $body) === false) {
                throw new RuntimeException('Failed to write file: ' . $savePath);
            }
        }
        return $response;
    }

    public function getOptions(): array
    {
        return $this->options;
    }

    public function setOptions(array $options = []): self
    {
        $this->options = array_merge($this->options, $options);
        return $this;
    }

    public function getClient(): ?TcpClient
    {
        return $this->client ?? ($this->requests[array_key_last($this->requests)] ?? null);
    }

    /**
     * 关闭当前连接并停止流式读取
     */
    public function close(): bool
    {
        $requests = $this->requests;
        $this->requests = [];
        $this->closeStream();
        foreach ($requests as $client) {
            $client->destroy();
        }
        return true;
    }

    private function closeStream(): bool
    {
        if ($this->client === null) {
            return true;
        }
        $client = $this->client;
        $this->client = null;
        $client->destroy();
        $this->streamParser = null;
        $this->streamCallback = null;
        return true;
    }

    protected function initStream(array $options): void
    {
        $callback = $options['stream'] instanceof Closure
            ? $options['stream']
            : ($options['stream_callback'] ?? null);
        if (!$callback instanceof Closure) {
            throw new InvalidArgumentException('stream must be a Closure or provide stream_callback');
        }

        $this->streamParser = new StreamParser(strtoupper($options['method']) === 'HEAD');
        $this->streamCallback = $callback;
        $parser = $this->streamParser;
        $client = $this->client;

        $client->on(Constants::EVENT_CLOSE, function () use ($client, $parser): void {
            if ($this->client === $client) {
                $parser->finish();
            }
        });
        $client->on(Constants::EVENT_DATA, function (mixed $data) use ($parser, $callback, $client): void {
            foreach ($parser->push((string)$data) as $event) {
                call_user_func($callback, $event, $client);
            }
            if ($parser->isComplete()) {
                $client->close();
            }
        });
    }

    protected function buildRequest(string $method, string $path, array $headers, string $body, string $version): string
    {
        $request = sprintf('%s %s HTTP/%s', $method, $path, $version) . "\r\n";
        foreach ($headers as $name => $value) {
            $request .= sprintf('%s: %s', $name, is_array($value) ? implode(', ', $value) : $value) . "\r\n";
        }
        return $request . "\r\n" . $body;
    }

    protected function handleRedirects(ResponseInterface $response, string $url, array $options): ResponseInterface
    {
        if (!$options['allow_redirects']) {
            return $response;
        }

        $statusCode = $response->getStatusCode();
        if (!in_array($statusCode, [301, 302, 303, 307, 308], true)) {
            return $response;
        }

        $location = $response->getHeaderLine('Location');
        if ($location === '') {
            return $response;
        }

        $redirects = (int)($options['_redirect_count'] ?? 0);
        if ($redirects >= (int)$options['max_redirects']) {
            throw new RuntimeException('Maximum redirects (' . $options['max_redirects'] . ') exceeded');
        }

        if (strtoupper($options['method']) !== 'HEAD' && in_array($statusCode, [301, 302, 303], true)) {
            $options['method'] = 'GET';
            $options['body'] = '';
            $options['json'] = $options['multipart'] = null;
            // 转成 GET 后必须清掉与 body 相关的头，否则会发出带 Content-Length 却无 body 的请求
            $options['headers'] = $this->removeHeader(
                (array)($options['headers'] ?? []),
                ['Content-Length', 'Content-Type', 'Content-Encoding', 'Transfer-Encoding']
            );
        }

        $options['query'] = [];
        $options['_redirect_count'] = $redirects + 1;
        return $this->request($this->resolveRedirectUrl($url, $location), $options);
    }

    /**
     * 解析跳转地址，兼容绝对地址、协议相对地址、仅 query、仅锚点与相对路径
     * @param string $currentUrl
     * @param string $location
     * @return string
     */
    protected function resolveRedirectUrl(string $currentUrl, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.\-]*://#i', $location)) {
            return $location;
        }

        $parsed = parse_url($currentUrl);
        if ($parsed === false) {
            return $location;
        }

        $scheme = $parsed['scheme'] ?? 'http';
        $origin = $scheme . '://' . ($parsed['host'] ?? '') . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        $currentPath = $parsed['path'] ?? '/';

        // 协议相对地址 //host/path
        if (str_starts_with($location, '//')) {
            return $scheme . ':' . $location;
        }

        // 仅 query：沿用当前 path
        if (str_starts_with($location, '?')) {
            return $origin . $currentPath . $location;
        }

        // 仅锚点：沿用当前 path 与 query
        if (str_starts_with($location, '#')) {
            $query = isset($parsed['query']) && $parsed['query'] !== '' ? '?' . $parsed['query'] : '';
            return $origin . $currentPath . $query . $location;
        }

        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }

        $directory = substr($currentPath, 0, (int)strrpos($currentPath, '/') + 1);
        return $origin . ($directory === '' ? '/' : $directory) . $location;
    }

    protected function buildMultipartBody(array $files, array $formData, string $boundary): string
    {
        $body = '';
        foreach ($formData as $name => $value) {
            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . $this->escapeHeaderParam((string)$name) . '"' . "\r\n\r\n";
            $body .= (is_array($value) ? implode(',', $value) : (string)$value) . "\r\n";
        }

        foreach ($files as $name => $file) {
            if (is_array($file)) {
                $path = (string)($file['path'] ?? $file['tmp_name'] ?? '');
                $filename = (string)($file['name'] ?? basename($path));
                $mimeType = (string)($file['type'] ?? 'application/octet-stream');
                $content = isset($file['content']) ? (string)$file['content'] : null;
            } else {
                $path = (string)$file;
                $filename = basename($path);
                $mimeType = 'application/octet-stream';
                $content = null;
            }

            if ($content === null) {
                if ($path === '' || !is_file($path)) {
                    throw new InvalidArgumentException('File not found: ' . $path);
                }
                $content = file_get_contents($path);
                if ($content === false) {
                    throw new RuntimeException('Failed to read file: ' . $path);
                }
            }

            $body .= '--' . $boundary . "\r\n";
            $body .= 'Content-Disposition: form-data; name="' . $this->escapeHeaderParam((string)$name) . '"; filename="' . $this->escapeHeaderParam($filename) . '"' . "\r\n";
            $body .= 'Content-Type: ' . $mimeType . "\r\n\r\n";
            $body .= $content . "\r\n";
        }

        return $body . '--' . $boundary . '--' . "\r\n";
    }

    private function readResponse(TcpClient $client, bool $async, bool $head, float $timeout, ?ProtocolInterface $custom): mixed
    {
        $protocol = $custom === null ? new Protocol($head) : null;
        $handler = $custom === null ? null : new ProtocolHandler($custom);
        $socket = $client->getSocket();
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        while (true) {
            $remaining = 0.0;
            if ($deadline !== null) {
                $remaining = $deadline - hrtime(true) / 1e9;
                if ($remaining <= 0) {
                    throw new RuntimeException('HTTP response timed out');
                }
                if (!$async) {
                    $socket->setOptions(['rw_timeout' => $remaining]);
                }
            }
            $bytes = $async ? $client->recv(['timeout' => $remaining]) : $socket->recv();
            if ($bytes === false) {
                throw new RuntimeException('HTTP response read failed');
            }
            if ($bytes === '') {
                if (!$async && $socket->isConnected()) {
                    continue;
                }
                $protocol?->finish();
                return $protocol?->unpack('');
            }
            if ($handler !== null) {
                $responses = [];
                $handler->handle($bytes, static function (mixed $response) use (&$responses): void {
                    $responses[] = $response;
                });
                if ($responses) {
                    return $responses[0];
                }
            } elseif ($protocol->push($bytes)) {
                return $protocol->unpack('');
            }
        }
    }

    private function mergeQuery(string $raw, array $query): string
    {
        if ($query === []) {
            return $raw;
        }
        $parts = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $part) {
            $name = urldecode(explode('=', $part, 2)[0]);
            $root = explode('[', $name, 2)[0];
            if (!array_key_exists($name, $query) && !array_key_exists($root, $query)) {
                $parts[] = $part;
            }
        }
        $additional = http_build_query($query);
        if ($additional !== '') {
            $parts[] = $additional;
        }
        return implode('&', $parts);
    }

    protected function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp((string)$key, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    protected function setHeader(array &$headers, string $name, string $value): void
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp((string)$key, $name) === 0) {
                $headers[$key] = $value;
                return;
            }
        }
        $headers[$name] = $value;
    }

    /**
     * 按名称移除请求头（不区分大小写）
     * @param array $headers
     * @param string|string[] $names
     * @return array
     */
    protected function removeHeader(array $headers, string|array $names): array
    {
        foreach ((array)$names as $name) {
            foreach (array_keys($headers) as $key) {
                if (strcasecmp((string)$key, $name) === 0) {
                    unset($headers[$key]);
                }
            }
        }

        return $headers;
    }

    /**
     * 转义 multipart 头参数：去掉 CR/LF 防止头注入，并按 RFC 7578 转义 " 与 \
     * @param string $value
     * @return string
     */
    protected function escapeHeaderParam(string $value): string
    {
        return addcslashes(str_replace(["\r", "\n"], '', $value), "\\\"");
    }
}
