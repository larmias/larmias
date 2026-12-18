<?php

declare(strict_types=1);

namespace Larmias\Client;

use Closure;
use InvalidArgumentException;
use Larmias\Client\Http\CookieJar;
use Larmias\Client\Http\Protocol;
use Larmias\Client\Http\Response;
use Larmias\Client\Http\StreamParser;
use Larmias\Client\Traits\AssertsHttpTokens;
use Larmias\Contracts\ProtocolInterface;
use Larmias\Support\ProtocolHandler;
use Larmias\Support\Traits\HasEvents;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

class HttpClient
{
    use HasEvents;
    use AssertsHttpTokens;

    /** 大文件上传时每次读取的字节数 */
    private const MULTIPART_CHUNK_SIZE = 65536;

    /** @var array<string, mixed> */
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
        'cookies' => false,
    ];

    protected ?TcpClient $client = null;

    protected ?StreamParser $streamParser = null;

    protected ?Closure $streamCallback = null;

    /** @var array<int, TcpClient> Ordinary requests currently in flight. */
    private array $requests = [];

    /** @var array<int, mixed> 响应头确认前暂存的最终响应流式事件 */
    private array $pendingStreamEvents = [];

    /** 是否已确认最终响应并开始向回调交付数据 */
    private bool $streamActive = false;

    /** 当前响应是待跟随的重定向，丢弃其响应体 */
    private bool $streamDiscardBody = false;

    private ?CookieJar $cookieJar = null;

    /**
     * @param array<string, mixed> $options
     */
    public function __construct(array $options = [])
    {
        $this->setOptions($options);
    }

    /**
     * 发起 HTTP 请求
     * @param array<string, mixed> $options
     * @throws Throwable
     */
    public function request(string $url, array $options = []): ResponseInterface
    {
        $options = array_merge($this->options, $options);
        $redirects = (int) ($options['_redirect_count'] ?? 0);

        while (true) {
            $parsedUrl = parse_url($url);
            if ($parsedUrl === false || ! isset($parsedUrl['host'])) {
                throw new InvalidArgumentException('Invalid URL: ' . $url);
            }

            $scheme = strtolower((string) ($parsedUrl['scheme'] ?? 'http'));
            if (! in_array($scheme, ['http', 'https'], true)) {
                throw new InvalidArgumentException('Unsupported URL scheme: ' . $scheme);
            }
            $host = (string) $parsedUrl['host'];
            $defaultPort = $scheme === 'https' ? 443 : 80;
            $port = (int) ($parsedUrl['port'] ?? $defaultPort);
            $cookiePath = $parsedUrl['path'] ?? '/';
            $path = $cookiePath;

            $query = $this->mergeQuery($parsedUrl['query'] ?? '', (array) $options['query']);
            if ($query !== '' || isset($parsedUrl['query'])) {
                $path .= '?' . $query;
            }

            $method = strtoupper((string) ($options['method'] ?? 'GET'));
            $headers = (array) ($options['headers'] ?? []);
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
                && ! $this->hasHeader($headers, 'Content-Type')
            ) {
                // 保持与旧版本一致：表单类方法的字符串 body 默认按 urlencoded 处理
                $this->setHeader($headers, 'Content-Type', 'application/x-www-form-urlencoded');
            }

            if (! empty($options['auth']) && is_array($options['auth'])) {
                [$username, $password] = array_values($options['auth']) + ['', ''];
                $this->setHeader($headers, 'Authorization', 'Basic ' . base64_encode($username . ':' . $password));
            }

            // 只有端口与 scheme 的默认端口一致时才省略，http://host:443 需要保留端口
            if (! $this->hasHeader($headers, 'Host')) {
                $this->setHeader($headers, 'Host', $host . ($port === $defaultPort ? '' : ':' . $port));
            }

            if (! $this->hasHeader($headers, 'User-Agent')) {
                $this->setHeader($headers, 'User-Agent', 'Larmias-HttpClient');
            }

            $useCookies = ! empty($options['cookies']);
            if ($useCookies && ! $this->hasHeader($headers, 'Cookie')) {
                $cookie = $this->getCookieJar()->headerFor($host, $cookiePath, $scheme === 'https');
                if ($cookie !== '') {
                    $this->setHeader($headers, 'Cookie', $cookie);
                }
            }

            $stream = (bool) $options['stream'];
            $timeout = (float) ($options['timeout'] ?? 3);
            $asyncRead = ! $stream && Runtime::getEventLoop() !== null && Runtime::isCo()
                && ($timeout <= 0 || Runtime::getTimer() !== null);
            if ($options['async'] && ! $stream && ! $asyncRead) {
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

            $multipart = null;
            if (! empty($options['multipart'])) {
                $boundary = '----' . bin2hex(random_bytes(16));
                $multipart = $this->prepareMultipart(
                    (array) ($options['multipart']['files'] ?? []),
                    (array) ($options['multipart']['form_data'] ?? []),
                    $boundary
                );
                $body = '';
                $this->setHeader($headers, 'Content-Type', 'multipart/form-data; boundary=' . $boundary);
                $this->setHeader($headers, 'Content-Length', (string) $multipart['length']);
            } elseif (
                is_string($body)
                && ! $this->hasHeader($headers, 'Content-Length')
                && ($body !== '' || in_array($method, ['POST', 'PUT', 'PATCH'], true))
            ) {
                $this->setHeader($headers, 'Content-Length', (string) strlen($body));
            }

            $version = (string) ($options['version'] ?? '1.1');
            $isHead = $method === 'HEAD';
            $this->closeStream();

            // 不能用 ??：显式传入的 null 会被当成"未设置"，必须直接取值再判断
            $protocol = $options['protocol'];
            if ($protocol === null) {
                $protocol = Protocol::class;
            }
            if (! is_string($protocol)) {
                throw new InvalidArgumentException('protocol must be a class name string');
            }

            $defaultProtocol = $isHead || $protocol === Protocol::class;
            $streamMultipart = $multipart !== null && $defaultProtocol && ! $stream;
            if ($multipart !== null && ! $streamMultipart) {
                $body = $this->multipartBody($multipart);
            }
            $request = $this->buildRequest($method, $path, $headers, (string) $body, $version);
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

            // 需要等响应头到达才能返回真实状态码，非协程环境无法让出执行权
            if ($stream && ! Runtime::isCo()) {
                throw new RuntimeException('Stream request requires a coroutine runtime');
            }

            // awaitStreamResponse() 靠 Runtime::sleep() 让出执行权，没有定时器时它是空操作，
            // 等待响应头会退化成忙等直到超时
            if ($stream && Runtime::getTimer() === null) {
                throw new RuntimeException('Stream request requires a timer');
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

            $response = null;
            if ($stream) {
                $this->client = $client;
                // 连接与等待响应头共用同一个截止时间，否则最坏耗时会翻倍
                $deadline = $timeout > 0 ? microtime(true) + $timeout : 0.0;
                try {
                    $client->connect();
                    if ($this->client !== $client) {
                        throw new RuntimeException('HTTP stream closed');
                    }
                    $this->initStream($options, (bool) $options['allow_redirects']);
                    $client->send($request);
                    $response = $this->awaitStreamResponse($client, $deadline);
                } catch (Throwable $e) {
                    if ($this->client === $client) {
                        $this->closeStream();
                    } else {
                        $client->destroy();
                    }
                    throw $e;
                }
            } else {
                $id = spl_object_id($client);
                $this->requests[$id] = $client;
                try {
                    $client->connect();
                    $custom = $defaultProtocol ? null : new $protocol();
                    if ($streamMultipart) {
                        if (! isset($this->requests[$id])) {
                            throw new RuntimeException('HTTP request aborted');
                        }
                        $this->sendMultipartRequest($client, $request, $multipart, $timeout > 0 ? microtime(true) + $timeout : null);
                    } elseif (! isset($this->requests[$id]) || ! $client->send($custom ? $custom->pack($request) : $request)) {
                        throw new RuntimeException('HTTP request send failed');
                    }
                    if ($asyncRead) {
                        $client->setOptions(['async' => true, 'buffered_recv' => true]);
                    }
                    $response = $this->readResponse($client, $asyncRead, $isHead, $timeout, $custom, $options['sink'] ?? null, $method . ' ' . $url);
                } finally {
                    unset($this->requests[$id]);
                    $client->destroy();
                }
            }

            if (! $response instanceof ResponseInterface) {
                throw new RuntimeException('Failed to get valid HTTP response');
            }

            if ($useCookies) {
                $this->getCookieJar()->store($response->getHeader('Set-Cookie'), $host, $cookiePath, $scheme === 'https');
            }

            try {
                $next = $this->prepareRedirect($response, $url, $options, $redirects);
            } catch (Throwable $e) {
                if ($stream) {
                    $this->closeStream();
                }
                throw $e;
            }
            if ($next !== null) {
                if ($stream) {
                    // 丢弃重定向响应已暂存的响应体并关闭旧连接，下一跳重新请求
                    $this->closeStream();
                }
                [$url, $options] = $next;
                ++$redirects;
                continue;
            }

            if ($stream) {
                return $this->activateStream($client, $response);
            }

            return $response;
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    public function get(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'GET']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function post(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'POST']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function put(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'PUT']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function delete(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'DELETE']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function patch(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'PATCH']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function head(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'HEAD']));
    }

    /**
     * @param array<string, mixed> $options
     */
    public function options(string $url, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, ['method' => 'OPTIONS']));
    }

    /**
     * @param array<mixed> $data
     * @param array<string, mixed> $options
     */
    public function json(string $url, array $data, array $options = []): ResponseInterface
    {
        return $this->request($url, array_merge($options, [
            'method' => 'POST',
            'json' => $data,
        ]));
    }

    /**
     * 上传文件（multipart/form-data）.
     * @param array<string, mixed> $files
     * @param array<string, mixed> $options
     */
    public function upload(string $url, array $files, array $options = []): ResponseInterface
    {
        $options['multipart'] = [
            'files' => $files,
            'form_data' => (array) ($options['form_data'] ?? []),
        ];
        // 必须显式置空：request() 会用实例默认值补齐未设置的键，只 unset 挡不住实例级 json
        $options['json'] = null;
        unset($options['form_data']);
        return $this->request($url, array_merge($options, ['method' => 'POST']));
    }

    /**
     * 下载文件到本地路径，响应体直接流式写入磁盘，不进内存.
     * @param array<string, mixed> $options
     */
    public function download(string $url, string $savePath, array $options = []): ResponseInterface
    {
        $directory = dirname($savePath);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true)) {
            throw new RuntimeException('Failed to create directory: ' . $directory);
        }

        // 每次下载使用独立临时文件，避免并发下载互相覆盖；完整成功后再替换目标
        [$temporaryPath, $handle] = $this->openTemporaryFile($savePath);

        $closed = false;
        try {
            $options['sink'] = $handle;
            $response = $this->request($url, $options);
            if (! fclose($handle)) {
                $closed = true;
                throw new RuntimeException('Failed to close temporary file: ' . $temporaryPath);
            }
            $closed = true;
            if (! @rename($temporaryPath, $savePath)) {
                throw new RuntimeException('Failed to write file: ' . $savePath);
            }
        } catch (Throwable $e) {
            if (! $closed) {
                @fclose($handle);
            }
            @unlink($temporaryPath);
            throw $e;
        }

        return $response;
    }

    public function getCookieJar(): CookieJar
    {
        return $this->cookieJar ??= new CookieJar();
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed> $options
     */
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
     * 关闭当前连接并停止流式读取.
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

    /**
     * @param array<string, mixed> $options
     */
    protected function initStream(array $options, bool $allowRedirects = false): void
    {
        $callback = $options['stream'] instanceof Closure
            ? $options['stream']
            : ($options['stream_callback'] ?? null);
        if (! $callback instanceof Closure) {
            throw new InvalidArgumentException('stream must be a Closure or provide stream_callback');
        }

        $this->streamParser = new StreamParser(strtoupper($options['method']) === 'HEAD');
        $this->streamCallback = $callback;
        $this->pendingStreamEvents = [];
        $this->streamActive = false;
        $this->streamDiscardBody = false;
        $parser = $this->streamParser;
        $client = $this->client;

        $client->on(Constants::EVENT_CLOSE, function () use ($client, $parser): void {
            if ($this->client !== $client) {
                return;
            }
            try {
                $parser->finish();
            } catch (Throwable $e) {
                // 服务端提前断开属于流式请求的常态，异常不能逃进事件循环
                $this->fireEvent(Constants::EVENT_ERROR, $e);
            } finally {
                // 响应头阶段还不清空引用，交由 request() 决定重定向或激活最终回调
                if ($this->streamActive) {
                    $this->client = null;
                    $this->streamParser = null;
                    $this->streamCallback = null;
                    $this->pendingStreamEvents = [];
                    $this->streamActive = false;
                    $this->streamDiscardBody = false;
                }
            }
        });
        $client->on(Constants::EVENT_ERROR, function (Throwable $e) use ($client): void {
            // 底层协议/解析错误必须原样转发，否则只会被转换后的 "Truncated HTTP response" 覆盖
            if ($this->client === $client) {
                $this->fireEvent(Constants::EVENT_ERROR, $e);
            }
        });
        $client->on(Constants::EVENT_DATA, function (mixed $data) use ($parser, $callback, $client, $allowRedirects): void {
            if ($this->client !== $client) {
                return;
            }
            try {
                $events = $parser->push((string) $data);
            } catch (Throwable $e) {
                // 解析失败时原始错误要保留下来，异常不能逃进事件循环
                $this->fireEvent(Constants::EVENT_ERROR, $e);
                $client->close();
                return;
            }

            foreach ($events as $event) {
                // 响应头由 request() 返回，不能再混进流式回调
                if ($event instanceof Response) {
                    if ($allowRedirects && $this->isRedirectResponse($event)) {
                        $this->streamDiscardBody = true;
                    }
                    continue;
                }
                if (! $this->streamActive) {
                    // 响应头确认前先暂存最终响应体或丢弃重定向响应体
                    if (! $this->streamDiscardBody) {
                        $this->pendingStreamEvents[] = $event;
                    }
                    continue;
                }
                call_user_func($callback, $event, $client);
            }
            if ($parser->isComplete()) {
                $client->close();
            }
        });
    }

    /**
     * @param array<string, mixed> $headers
     */
    protected function buildRequest(string $method, string $path, array $headers, string $body, string $version): string
    {
        $this->assertToken('method', $method);
        $this->assertNoCrlf('path', $path);
        if (preg_match('/^\d\.\d$/', $version) !== 1) {
            throw new InvalidArgumentException('Invalid HTTP version: ' . $version);
        }

        $request = sprintf('%s %s HTTP/%s', $method, $path, $version) . "\r\n";
        foreach ($headers as $name => $value) {
            $this->assertToken('header name', (string) $name);
            $values = is_array($value) ? $value : [$value];
            foreach ($values as $item) {
                $this->assertNoCrlf('header value of ' . $name, (string) $item);
            }
            // Cookie 多值必须用 '; ' 分隔，其余头按 RFC 7230 用 ', '
            $separator = strcasecmp((string) $name, 'Cookie') === 0 ? '; ' : ', ';
            $request .= sprintf('%s: %s', $name, implode($separator, $values)) . "\r\n";
        }
        return $request . "\r\n" . $body;
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function handleRedirects(ResponseInterface $response, string $url, array $options): ResponseInterface
    {
        $next = $this->prepareRedirect($response, $url, $options, (int) ($options['_redirect_count'] ?? 0));
        if ($next === null) {
            return $response;
        }

        return $this->request($next[0], $next[1]);
    }

    /**
     * 计算重定向后的目标地址与选项，无需重定向时返回 null.
     * @param array<string, mixed> $options
     * @return null|array{0: string, 1: array<string, mixed>}
     */
    protected function prepareRedirect(ResponseInterface $response, string $url, array $options, int $redirects): ?array
    {
        if (! $options['allow_redirects']) {
            return null;
        }

        $statusCode = $response->getStatusCode();
        if (! in_array($statusCode, [301, 302, 303, 307, 308], true)) {
            return null;
        }

        $location = $response->getHeaderLine('Location');
        if ($location === '') {
            return null;
        }

        if ($redirects >= (int) $options['max_redirects']) {
            throw new RuntimeException('Maximum redirects (' . $options['max_redirects'] . ') exceeded');
        }

        $method = strtoupper((string) ($options['method'] ?? 'GET'));
        // 301/302 只把 POST 改成 GET；303 保留 HEAD，其余改 GET；307/308 保留方法与请求体
        $convertToGet = ($statusCode === 301 || $statusCode === 302) && $method === 'POST';
        $convertToGet = $convertToGet || ($statusCode === 303 && $method !== 'HEAD');
        if ($convertToGet) {
            $options['method'] = 'GET';
            $options['body'] = '';
            $options['json'] = $options['multipart'] = null;
            // 转成 GET 后必须清掉与 body 相关的头，否则会发出带 Content-Length 却无 body 的请求
            $options['headers'] = $this->removeHeader(
                (array) ($options['headers'] ?? []),
                ['Content-Length', 'Content-Type', 'Content-Encoding', 'Transfer-Encoding']
            );
        }

        $options['query'] = [];
        $options['_redirect_count'] = $redirects + 1;

        $target = $this->resolveRedirectUrl($url, $location);
        // 跨源跳转不能带上原站点的凭据
        if ($this->originOf($target) !== $this->originOf($url)) {
            $options['headers'] = $this->removeHeader(
                (array) ($options['headers'] ?? []),
                ['Authorization', 'Proxy-Authorization', 'Cookie']
            );
            $options['auth'] = null;
        }

        // 上一跳的响应体已经写进 sink，跳转后必须清空，否则最终内容会追加在后面
        if (is_resource($options['sink'] ?? null)) {
            rewind($options['sink']);
            ftruncate($options['sink'], 0);
        }

        return [$target, $options];
    }

    /**
     * 归一化的 scheme://host:port，用于判断跳转是否跨源.
     */
    protected function originOf(string $url): string
    {
        $parsed = parse_url($url);
        if ($parsed === false || ! isset($parsed['host'])) {
            return '';
        }

        $scheme = strtolower((string) ($parsed['scheme'] ?? 'http'));
        $port = (int) ($parsed['port'] ?? ($scheme === 'https' ? 443 : 80));

        return $scheme . '://' . strtolower((string) $parsed['host']) . ':' . $port;
    }

    /**
     * 按 RFC 3986 解析 URI 引用并消解路径中的 . 与 ..
     */
    protected function resolveRedirectUrl(string $currentUrl, string $location): string
    {
        $base = $this->parseUriReference($currentUrl);
        $ref = $this->parseUriReference($location);

        if ($ref['scheme'] !== null) {
            $target = $ref;
            $target['path'] = $this->removeDotSegments($ref['path']);
        } elseif ($ref['authority'] !== null) {
            $target = [
                'scheme' => $base['scheme'],
                'authority' => $ref['authority'],
                'path' => $this->removeDotSegments($ref['path']),
                'query' => $ref['query'],
                'fragment' => $ref['fragment'],
            ];
        } elseif ($ref['path'] === '') {
            $target = [
                'scheme' => $base['scheme'],
                'authority' => $base['authority'],
                'path' => $base['path'],
                'query' => $ref['query'] !== null ? $ref['query'] : $base['query'],
                'fragment' => $ref['fragment'],
            ];
        } else {
            $path = str_starts_with($ref['path'], '/')
                ? $this->removeDotSegments($ref['path'])
                : $this->removeDotSegments($this->mergeUriPath($base, $ref['path']));
            $target = [
                'scheme' => $base['scheme'],
                'authority' => $base['authority'],
                'path' => $path,
                'query' => $ref['query'],
                'fragment' => $ref['fragment'],
            ];
        }

        $result = '';
        if ($target['scheme'] !== null) {
            $result .= $target['scheme'] . ':';
        }
        if ($target['authority'] !== null) {
            $result .= '//' . $target['authority'];
        }
        $result .= $target['path'];
        if ($target['query'] !== null) {
            $result .= '?' . $target['query'];
        }
        if ($target['fragment'] !== null) {
            $result .= '#' . $target['fragment'];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $files
     * @param array<string, mixed> $formData
     */
    protected function buildMultipartBody(array $files, array $formData, string $boundary): string
    {
        return $this->multipartBody($this->prepareMultipart($files, $formData, $boundary));
    }

    /**
     * 只计算 multipart 各部分的精确长度与来源，不在内存中拼接文件内容.
     * @param array<string, mixed> $files
     * @param array<string, mixed> $formData
     * @return array{parts: array<int, array{prefix: string, path: ?string, value: string, size: int, suffix: string}>, closing: string, length: int}
     */
    protected function prepareMultipart(array $files, array $formData, string $boundary): array
    {
        $parts = [];
        $length = 0;
        foreach ($formData as $name => $value) {
            $prefix = '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $this->escapeHeaderParam((string) $name) . '"' . "\r\n\r\n";
            $value = is_array($value) ? implode(',', $value) : (string) $value;
            $suffix = "\r\n";
            $parts[] = ['prefix' => $prefix, 'path' => null, 'value' => $value, 'size' => strlen($value), 'suffix' => $suffix];
            $length += strlen($prefix) + strlen($value) + strlen($suffix);
        }

        foreach ($files as $name => $file) {
            if (is_array($file)) {
                $path = (string) ($file['path'] ?? $file['tmp_name'] ?? '');
                $filename = (string) ($file['name'] ?? basename($path));
                $mimeType = (string) ($file['type'] ?? 'application/octet-stream');
                $content = isset($file['content']) ? (string) $file['content'] : null;
            } else {
                $path = (string) $file;
                $filename = basename($path);
                $mimeType = 'application/octet-stream';
                $content = null;
            }

            if ($content === null) {
                if ($path === '' || ! is_file($path)) {
                    throw new InvalidArgumentException('File not found: ' . $path);
                }
                if (! is_readable($path)) {
                    throw new RuntimeException('Failed to read file: ' . $path);
                }
                $size = filesize($path);
                if ($size === false) {
                    throw new RuntimeException('Failed to read file: ' . $path);
                }
                $fromPath = true;
                $content = '';
            } else {
                $fromPath = false;
                $size = strlen($content);
            }

            $prefix = '--' . $boundary . "\r\n"
                . 'Content-Disposition: form-data; name="' . $this->escapeHeaderParam((string) $name) . '"; filename="' . $this->escapeHeaderParam($filename) . '"' . "\r\n"
                . 'Content-Type: ' . $mimeType . "\r\n\r\n";
            $suffix = "\r\n";
            $parts[] = [
                'prefix' => $prefix,
                'path' => $fromPath ? $path : null,
                'value' => $content,
                'size' => $size,
                'suffix' => $suffix,
            ];
            $length += strlen($prefix) + $size + strlen($suffix);
        }

        $closing = '--' . $boundary . '--' . "\r\n";
        $length += strlen($closing);

        return ['parts' => $parts, 'closing' => $closing, 'length' => $length];
    }

    /**
     * @param array{parts: array<int, array{prefix: string, path: ?string, value: string, size: int, suffix: string}>, closing: string, length: int} $multipart
     */
    protected function sendMultipartRequest(TcpClient $client, string $head, array $multipart, ?float $deadline): void
    {
        $this->sendRequestChunk($client, $head, $deadline);
        foreach ($multipart['parts'] as $part) {
            $this->sendRequestChunk($client, $part['prefix'], $deadline);
            if ($part['path'] !== null) {
                $this->sendFileChunked($client, $part['path'], $part['size'], $deadline);
            } else {
                $this->sendRequestChunk($client, $part['value'], $deadline);
            }
            $this->sendRequestChunk($client, $part['suffix'], $deadline);
        }
        $this->sendRequestChunk($client, $multipart['closing'], $deadline);
    }

    /**
     * @param array<string, mixed> $headers
     */
    protected function hasHeader(array $headers, string $name): bool
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<string, mixed> $headers
     */
    protected function setHeader(array &$headers, string $name, string $value): void
    {
        foreach (array_keys($headers) as $key) {
            if (strcasecmp((string) $key, $name) === 0) {
                $headers[$key] = $value;
                return;
            }
        }
        $headers[$name] = $value;
    }

    /**
     * 按名称移除请求头（不区分大小写）.
     * @param array<string, mixed> $headers
     * @param string|string[] $names
     * @return array<string, mixed>
     */
    protected function removeHeader(array $headers, array|string $names): array
    {
        foreach ((array) $names as $name) {
            foreach (array_keys($headers) as $key) {
                if (strcasecmp((string) $key, $name) === 0) {
                    unset($headers[$key]);
                }
            }
        }

        return $headers;
    }

    /**
     * 转义 multipart 头参数：去掉 CR/LF 防止头注入，并按 RFC 7578 转义 " 与 \.
     */
    protected function escapeHeaderParam(string $value): string
    {
        return addcslashes(str_replace(["\r", "\n"], '', $value), '\"');
    }

    /**
     * 在目标文件所在目录创建唯一临时文件.
     * @return array{0: string, 1: resource}
     */
    private function openTemporaryFile(string $savePath): array
    {
        $directory = dirname($savePath);
        $base = basename($savePath);
        $path = '';
        for ($i = 0; $i < 5; ++$i) {
            $path = $directory . DIRECTORY_SEPARATOR . '.' . $base . '.' . bin2hex(random_bytes(8)) . '.part';
            $handle = @fopen($path, 'xb');
            if ($handle !== false) {
                return [$path, $handle];
            }
        }

        throw new RuntimeException('Failed to open file: ' . $path);
    }

    private function closeStream(): bool
    {
        $client = $this->client;
        $this->client = null;
        $this->streamParser = null;
        $this->streamCallback = null;
        $this->pendingStreamEvents = [];
        $this->streamActive = false;
        $this->streamDiscardBody = false;
        if ($client !== null) {
            $client->destroy();
        }
        return true;
    }

    /**
     * 判断响应是否为可跟随的重定向.
     */
    private function isRedirectResponse(ResponseInterface $response): bool
    {
        return in_array($response->getStatusCode(), [301, 302, 303, 307, 308], true)
            && $response->getHeaderLine('Location') !== '';
    }

    /**
     * 激活最终响应的流式回调，并补发响应头阶段已缓冲的响应体.
     */
    private function activateStream(TcpClient $client, ResponseInterface $response): ResponseInterface
    {
        $parser = $this->streamParser;
        $callback = $this->streamCallback;
        $this->streamActive = true;
        $pending = $this->pendingStreamEvents;
        $this->pendingStreamEvents = [];

        if ($callback !== null) {
            try {
                foreach ($pending as $event) {
                    call_user_func($callback, $event, $client);
                }
            } catch (Throwable $e) {
                if ($this->client === $client) {
                    $this->closeStream();
                } else {
                    $client->destroy();
                }
                throw $e;
            }
        }

        if ($this->client === $client && ($parser === null || $parser->isComplete() || ! $client->isConnected())) {
            $this->closeStream();
        }

        return $response;
    }

    /**
     * 等响应头到达后返回真实响应，调用方才能拿到状态码与响应头.
     * @param float $deadline 绝对截止时间（microtime），0 表示不限
     */
    private function awaitStreamResponse(TcpClient $client, float $deadline): ResponseInterface
    {
        $parser = $this->streamParser;

        while ($parser->getResponse() === null) {
            if ($this->client !== $client || ! $client->isConnected()) {
                throw new RuntimeException('HTTP stream closed before response headers');
            }
            if ($deadline > 0 && microtime(true) >= $deadline) {
                throw new RuntimeException('HTTP response timed out');
            }
            Runtime::sleep(0.01);
        }

        return $parser->getResponse();
    }

    /**
     * @return array{scheme: ?string, authority: ?string, path: string, query: ?string, fragment: ?string}
     */
    private function parseUriReference(string $uri): array
    {
        $matched = preg_match(
            '~^(?:([A-Za-z][A-Za-z0-9+.\-]*):)?(?://([^/?#]*))?([^?#]*)(?:\?([^#]*))?(?:#(.*))?$~s',
            $uri,
            $matches,
            PREG_UNMATCHED_AS_NULL
        );
        if ($matched !== 1) {
            return [
                'scheme' => null,
                'authority' => null,
                'path' => '',
                'query' => null,
                'fragment' => null,
            ];
        }

        return [
            'scheme' => $matches[1] ?? null,
            'authority' => $matches[2] ?? null,
            'path' => $matches[3],
            'query' => $matches[4] ?? null,
            'fragment' => $matches[5] ?? null,
        ];
    }

    /**
     * @param array{scheme: ?string, authority: ?string, path: string, query: ?string, fragment: ?string} $base
     */
    private function mergeUriPath(array $base, string $path): string
    {
        if ($base['authority'] !== null && $base['path'] === '') {
            return '/' . $path;
        }
        $pos = strrpos($base['path'], '/');
        if ($pos === false) {
            return $path;
        }

        return substr($base['path'], 0, $pos + 1) . $path;
    }

    private function removeDotSegments(string $path): string
    {
        $input = $path;
        $output = '';
        while ($input !== '') {
            if (str_starts_with($input, '../')) {
                $input = substr($input, 3);
            } elseif (str_starts_with($input, './')) {
                $input = substr($input, 2);
            } elseif (str_starts_with($input, '/./')) {
                $input = '/' . substr($input, 3);
            } elseif ($input === '/.') {
                $input = '/';
            } elseif (str_starts_with($input, '/../')) {
                $input = '/' . substr($input, 4);
                $output = $this->removeLastUriSegment($output);
            } elseif ($input === '/..') {
                $input = '/';
                $output = $this->removeLastUriSegment($output);
            } elseif ($input === '.' || $input === '..') {
                $input = '';
            } else {
                $next = $input[0] === '/' ? strpos($input, '/', 1) : strpos($input, '/');
                if ($next === false) {
                    $output .= $input;
                    $input = '';
                } else {
                    $output .= substr($input, 0, $next);
                    $input = substr($input, $next);
                }
            }
        }

        return $output;
    }

    private function removeLastUriSegment(string $output): string
    {
        $pos = strrpos($output, '/');

        return $pos === false ? '' : substr($output, 0, $pos);
    }

    /**
     * @param array{parts: array<int, array{prefix: string, path: ?string, value: string, size: int, suffix: string}>, closing: string, length: int} $multipart
     */
    private function multipartBody(array $multipart): string
    {
        $body = '';
        foreach ($multipart['parts'] as $part) {
            $body .= $part['prefix'];
            if ($part['path'] !== null) {
                $content = file_get_contents($part['path']);
                if ($content === false) {
                    throw new RuntimeException('Failed to read file: ' . $part['path']);
                }
                $body .= $content;
            } else {
                $body .= $part['value'];
            }
            $body .= $part['suffix'];
        }

        return $body . $multipart['closing'];
    }

    private function sendRequestChunk(TcpClient $client, string $data, ?float $deadline): void
    {
        if ($data === '') {
            return;
        }
        $options = [];
        if ($deadline !== null) {
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException('HTTP request send timed out');
            }
            $options['timeout'] = $remaining;
        }
        if ($client->send($data, $options) === false) {
            throw new RuntimeException('HTTP request send failed');
        }
    }

    private function sendFileChunked(TcpClient $client, string $path, int $size, ?float $deadline): void
    {
        $handle = fopen($path, 'rb');
        if ($handle === false) {
            throw new RuntimeException('Failed to read file: ' . $path);
        }
        try {
            $remaining = $size;
            while ($remaining > 0) {
                $chunk = fread($handle, min(self::MULTIPART_CHUNK_SIZE, $remaining));
                if ($chunk === false) {
                    throw new RuntimeException('Failed to read file: ' . $path);
                }
                if ($chunk === '') {
                    if (feof($handle)) {
                        throw new RuntimeException('File truncated during upload: ' . $path);
                    }
                    continue;
                }
                $this->sendRequestChunk($client, $chunk, $deadline);
                $remaining -= strlen($chunk);
            }
        } finally {
            fclose($handle);
        }
    }

    private function readResponse(TcpClient $client, bool $async, bool $head, float $timeout, ?ProtocolInterface $custom, mixed $sink = null, string $request = ''): mixed
    {
        if ($custom !== null && is_resource($sink)) {
            throw new InvalidArgumentException('sink is not supported with a custom protocol');
        }

        $protocol = $custom === null ? new Protocol($head, $sink) : null;
        $handler = $custom === null ? null : new ProtocolHandler($custom);
        $socket = $client->getSocket();
        $deadline = $timeout > 0 ? hrtime(true) / 1e9 + $timeout : null;
        while (true) {
            $remaining = 0.0;
            if ($deadline !== null) {
                $remaining = $deadline - hrtime(true) / 1e9;
                if ($remaining <= 0) {
                    throw new RuntimeException(sprintf('HTTP response timed out after %.3fs (%s)', $timeout, $request));
                }
                if (! $async) {
                    $socket->setOptions(['rw_timeout' => $remaining]);
                }
            }
            try {
                $bytes = $async ? $client->recv(['timeout' => $remaining]) : $socket->recv();
            } catch (RuntimeException $e) {
                // 异步读的超时由底层抛出，这里补上请求上下文，避免上层只看到无主语的 "read timed out"
                if (! str_contains($e->getMessage(), 'timed out')) {
                    throw $e;
                }
                throw new RuntimeException(sprintf('HTTP response timed out after %.3fs (%s)', $timeout, $request), 0, $e);
            }
            if ($bytes === false) {
                throw new RuntimeException(sprintf('HTTP response read failed (%s)', $request));
            }
            if ($bytes === '') {
                if (! $async && $socket->isConnected()) {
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

    /**
     * @param array<mixed> $query
     */
    private function mergeQuery(string $raw, array $query): string
    {
        if ($query === []) {
            return $raw;
        }
        $parts = [];
        foreach ($raw === '' ? [] : explode('&', $raw) as $part) {
            $name = urldecode(explode('=', $part, 2)[0]);
            $root = explode('[', $name, 2)[0];
            if (! array_key_exists($name, $query) && ! array_key_exists($root, $query)) {
                $parts[] = $part;
            }
        }
        $additional = http_build_query($query);
        if ($additional !== '') {
            $parts[] = $additional;
        }
        return implode('&', $parts);
    }
}
