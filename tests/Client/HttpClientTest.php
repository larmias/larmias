<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Fiber;
use Larmias\Client\Http\Protocol;
use Larmias\Client\Http\Response;
use Larmias\Client\Http\SseEvent;
use Larmias\Client\Http\StreamParser;
use Larmias\Client\HttpClient;
use Larmias\Client\Runtime;
use Larmias\Client\TcpClient;
use Larmias\Client\WebSocketClient;
use Larmias\Engine\Swoole;
use Larmias\Engine\WorkerMan;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\Channel;
use Throwable;
use UnexpectedValueException;
use Workerman\Timer;
use Workerman\Worker;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class HttpClientTest extends TestCase
{
    use StartsLocalServer;

    protected static ?string $testServerScript = __DIR__ . '/server/http_test_server.php';

    protected static string $baseUrl;

    public static function setUpBeforeClass(): void
    {
        if (static::disableTestServersInEngine()) {
            return;
        }
        static::startTestServer();
        static::$baseUrl = static::serverUrl();
    }

    public static function tearDownAfterClass(): void
    {
        static::stopAllTestServers();
        static::$testServersDisabled = false;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->requireEngineProcess();
        $this->skipIfTestServersDisabled();
    }

    public function testGetQuery(): void
    {
        $client = new HttpClient();
        $response = $client->get(static::$baseUrl . '/query?a=1', [
            'query' => ['b' => 2],
        ]);

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(['a' => '1', 'b' => '2'], json_decode((string)$response->getBody(), true));
    }

    public function testPostFormAndJson(): void
    {
        $client = new HttpClient();
        $form = $client->post(static::$baseUrl . '/echo', ['body' => ['name' => 'larmias']]);
        $this->assertSame('name=larmias', (string)$form->getBody());

        $json = $client->json(static::$baseUrl . '/json', ['name' => 'larmias']);
        $this->assertSame(['name' => 'larmias'], json_decode((string)$json->getBody(), true));
    }

    public function testResponseBoundaries(): void
    {
        $client = new HttpClient();
        $response = $client->get(static::$baseUrl . '/close-body');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('hello', (string)$response->getBody());
        $this->expectException(RuntimeException::class);
        $client->get(static::$baseUrl . '/truncated');
    }

    #[TestWith([true])]
    public function testCoroutineResponseWithSwoole(bool $enableHooks): void
    {
        $this->requireExtension('swoole');
        $this->requireEngine('swoole');
        $hooks = \Swoole\Runtime::getHookFlags();
        $previous = [Runtime::getCoroutine(), Runtime::getEventLoop(), Runtime::getTimer()];
        try {
            $flags = $enableHooks ? SWOOLE_HOOK_ALL : 0;
            Coroutine::set(['hook_flags' => $flags]);
            Runtime::setCoroutine(new Swoole\Coroutine());
            Runtime::setEventLoop(new Swoole\EventLoop());
            Runtime::setTimer(new Swoole\Timer());
            $this->runInCoroutine(function () use ($flags): void {
                self::assertSame($flags, \Swoole\Runtime::getHookFlags());
                $this->checkCoroutineResponses();
            });
        } finally {
            Coroutine::set(['hook_flags' => $hooks]);
            Runtime::setCoroutine($previous[0]);
            Runtime::setEventLoop($previous[1]);
            Runtime::setTimer($previous[2]);
        }
    }

    public function testCoroutineResponseWithWorkermanFiber(): void
    {
        $this->requireEngine('workerman');
        $previous = [Runtime::getCoroutine(), Runtime::getEventLoop(), Runtime::getTimer()];
        $previousEvent = Worker::$globalEvent;
        $previousClass = Worker::$eventLoopClass;
        try {
            Worker::$eventLoopClass = \Workerman\Events\Fiber::class;
            Worker::$globalEvent = new \Workerman\Events\Fiber();
            \Workerman\Coroutine::init();
            Timer::init(Worker::$globalEvent);
            Runtime::setCoroutine(new WorkerMan\Coroutine());
            Runtime::setEventLoop(new WorkerMan\EventLoop());
            Runtime::setTimer(new WorkerMan\Timer());
            $completed = false;
            $failure = null;
            \Workerman\Coroutine::create(function () use (&$completed, &$failure): void {
                try {
                    self::assertNotNull(Fiber::getCurrent());
                    $this->checkCoroutineResponses();
                    $completed = true;
                } catch (Throwable $e) {
                    $failure = $e;
                }
            });
            Runtime::getEventLoop()->run();
            if ($failure !== null) {
                throw $failure;
            }
            self::assertTrue($completed);
        } finally {
            Runtime::setCoroutine($previous[0]);
            Runtime::setEventLoop($previous[1]);
            Runtime::setTimer($previous[2]);
            Worker::$globalEvent = $previousEvent;
            Worker::$eventLoopClass = $previousClass;
            \Workerman\Coroutine::init();
            Timer::init($previousEvent);
        }
    }

    public function testTimeoutIsDistinctFromCleanEof(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('timed out');
        (new HttpClient())->get(static::$baseUrl . '/slow', ['timeout' => 0.05]);
    }

    public function testPrematureEofInChunkAndTrailers(): void
    {
        foreach (["4\r\nab", "3\r\nabc\r\n0\r\nX-Test: v\r\n"] as $incomplete) {
            $parser = new StreamParser();
            $parser->push("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n" . $incomplete);
            try {
                $parser->finish();
                self::fail('Expected truncated chunked response');
            } catch (RuntimeException $e) {
                self::assertSame('Truncated HTTP response', $e->getMessage());
            }
        }
    }

    public function testChunkBoundariesAndTrailers(): void
    {
        $body = "xy\r\n0\r\n\r\nz";
        $wire = "HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\na;x=y\r\n{$body}\r\n0\r\nX-Count: 1\r\n\r\n";
        $stream = new StreamParser();
        $chunks = [];
        foreach (str_split($wire) as $byte) {
            foreach ($stream->push($byte) as $event) {
                if (is_string($event)) {
                    $chunks[] = $event;
                }
            }
        }
        self::assertSame($body, implode('', $chunks));
        self::assertTrue($stream->isComplete());
        $protocol = new Protocol();
        self::assertSame(strlen($wire), $protocol->input($wire . 'next'));
        self::assertSame($body, (string)$protocol->unpack($wire)->getBody());
    }

    public function testFixedLengthStreamsFinish(): void
    {
        foreach (['', "data: x\n\n"] as $body) {
            $parser = new StreamParser();
            $events = $parser->push("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\nContent-Length: "
                . strlen($body) . "\r\n\r\n" . $body);
            self::assertCount($body === '' ? 1 : 2, $events);
            self::assertTrue($parser->isComplete());
        }
    }

    public function testQueryAndRedirectMethod(): void
    {
        $client = new HttpClient();
        $target = '/raw?tag=x&tag=y&a.b=%2f';
        self::assertSame($target, $client->get(static::$baseUrl . $target)->getHeaderLine('X-Target'));
        self::assertSame('/raw?a.b=%2f&tag=z', $client->get(static::$baseUrl . $target, ['query' => ['tag' => 'z']])->getHeaderLine('X-Target'));
        foreach ([301, 302, 303, 307, 308] as $code) {
            $options = ['allow_redirects' => true, 'headers' => ['X-Code' => $code], 'query' => ['from' => 'client']];
            $response = $client->head(static::$baseUrl . '/move', $options);
            self::assertSame('HEAD', $response->getHeaderLine('X-Method'));
            self::assertSame('/raw?from=server', $response->getHeaderLine('X-Target'));
            if ($code >= 307) {
                $response = $client->post(static::$baseUrl . '/move', $options + ['body' => 'payload']);
                self::assertSame('POST', $response->getHeaderLine('X-Method'));
                self::assertSame('payload', (string)$response->getBody());
            }
        }
    }

    public function testHttpsAndWssAuthenticatePeer(): void
    {
        $dir = LARMIAS_RUNTIME_PATH;
        $config = $dir . '/openssl.cnf';
        file_put_contents($config, "[req]\ndistinguished_name=dn\n[dn]\n[ca]\nbasicConstraints=critical,CA:TRUE\n"
            . "[server]\nbasicConstraints=CA:FALSE\nsubjectAltName=IP:127.0.0.1\nextendedKeyUsage=serverAuth\n");
        $options = ['config' => $config, 'private_key_bits' => 2048, 'digest_alg' => 'sha256'];
        $caKey = openssl_pkey_new($options);
        $caRequest = openssl_csr_new(['commonName' => 'Larmias test CA'], $caKey, $options);
        $ca = openssl_csr_sign($caRequest, null, $caKey, 1, $options + ['x509_extensions' => 'ca'], 1);
        $key = openssl_pkey_new($options);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key, $options);
        $cert = openssl_csr_sign($request, $ca, $caKey, 1, $options + ['x509_extensions' => 'server'], 2);
        self::assertTrue(openssl_x509_export_to_file($ca, $dir . '/ca.pem'));
        self::assertTrue(openssl_x509_export($cert, $pem));
        self::assertTrue(openssl_pkey_export($key, $private, null, $options));
        file_put_contents($dir . '/server.pem', $pem . $private);
        $port = static::startTestServer(__DIR__ . '/server/tls_test_server.php', args: [$dir . '/server.pem']);
        foreach (['https', 'wss'] as $scheme) {
            foreach (['trusted', 'unknown-ca', 'wrong-name'] as $case) {
                $ssl = $case === 'unknown-ca' ? [] : ['cafile' => $dir . '/ca.pem'];
                if ($case === 'wrong-name') {
                    $ssl['peer_name'] = 'mismatch.invalid';
                }
                $url = "{$scheme}://127.0.0.1:{$port}/";
                try {
                    if ($scheme === 'https') {
                        $response = (new HttpClient())->get($url, ['ssl' => $ssl, 'timeout' => 0.3]);
                    } else {
                        $client = new WebSocketClient(['uri' => $url, 'ssl_options' => $ssl, 'timeout' => 0.3]);
                        $client->connect();
                        $client->close();
                    }
                } catch (RuntimeException $e) {
                    self::assertNotSame('trusted', $case, $e->getMessage());
                    continue;
                }
                self::assertSame('trusted', $case, "{$scheme} accepted an invalid certificate");
                if ($scheme === 'https') {
                    self::assertSame('ok', (string)$response->getBody());
                }
            }
        }
    }

    public function testHead(): void
    {
        $client = new HttpClient();
        $response = $client->head(static::$baseUrl . '/head');

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame('5', $response->getHeaderLine('Content-Length'));
        $this->assertSame('', (string)$response->getBody());
    }

    public function testRedirect(): void
    {
        $client = new HttpClient();
        $response = $client->get(static::$baseUrl . '/redirect');

        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('/target', $response->getHeaderLine('Location'));

        $followed = $client->get(static::$baseUrl . '/redirect', ['allow_redirects' => true]);
        $this->assertSame('redirected', (string)$followed->getBody());
    }

    public function testUploadAndDownload(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($file, 'file-content');

        $client = new HttpClient();
        $uploaded = $client->upload(static::$baseUrl . '/upload', [
            'attachment' => ['path' => $file, 'name' => 'test.txt', 'type' => 'text/plain'],
        ], ['form_data' => ['note' => 'hello']]);
        $data = json_decode((string)$uploaded->getBody(), true);

        $this->assertSame('hello', $data['fields']['note']);
        $this->assertSame('test.txt', $data['files']['attachment']['name']);
        $this->assertSame('file-content', $data['files']['attachment']['content']);

        $target = sys_get_temp_dir() . '/larmias-download-' . random_int(1, 999999) . '/payload.bin';
        $downloaded = $client->download(static::$baseUrl . '/download', $target);
        $this->assertSame(200, $downloaded->getStatusCode());
        $this->assertSame(base64_decode('AAECAwQFBgcICQ=='), file_get_contents($target));

        unlink($file);
        unlink($target);
        rmdir(dirname($target));
    }

    public function testTcpDeadlineAcrossFragmentsPreservesBufferedResponse(): void
    {
        $client = new TcpClient([
            'port' => parse_url(static::$baseUrl, PHP_URL_PORT),
            'rw_timeout' => 1,
            'protocol' => Protocol::class,
        ]);
        $client->connect();
        try {
            $client->send("GET /trickle HTTP/1.1\r\nHost: localhost\r\nConnection: close\r\n\r\n");
            $start = hrtime(true);
            self::assertFalse($client->recv(['timeout' => 0.05]));
            self::assertLessThan(250, (hrtime(true) - $start) / 1e6);
            self::assertSame('aaaaaaaa', (string)$client->recv(['timeout' => 1])->getBody());
        } finally {
            $client->destroy();
        }
    }

    public function testRepeatedHeadersAndStreamFields(): void
    {
        $parser = new StreamParser();
        [$response] = $parser->push("HTTP/1.1 200 OK\r\nSet-Cookie: a\r\nset-cookie: b\r\nSet-Cookie: c\r\nContent-Type: text/event-stream\r\n\r\n");
        self::assertSame(['a', 'b', 'c'], $response->getHeader('SET-COOKIE'));
        self::assertSame(['a', 'b', 'c', 'd'], $response->withAddedHeader('set-cookie', 'd')->getHeader('Set-Cookie'));
        self::assertSame(['d'], $response->withHeader('set-cookie', 'd')->getHeader('SET-cookie'));
        self::assertFalse($response->withoutHeader('SET-COOKIE')->hasHeader('set-cookie'));
        self::assertSame(['a', 'b', 'c'], $response->getHeaders()['Set-Cookie']);

        $messages = [];
        foreach (str_split(": heartbeat\r\n\r\ndata:\n\ndata:   first  \r\ndata: second\r\n\n") as $byte) {
            foreach ($parser->push($byte) as $event) {
                $messages[] = $event->getData();
            }
        }
        self::assertSame(['', "  first  \nsecond"], $messages);
    }

    public function testStreamParser(): void
    {
        $parser = new StreamParser();
        $events = $parser->push("HTTP/1.1 200 OK\r\nContent-Type: text/event-stream\r\n\r\n");
        $this->assertCount(1, $events);
        $this->assertInstanceOf(Response::class, $events[0]);

        $events = $parser->push("id: 1\nevent: message\ndata: hello\n\n");
        $this->assertCount(1, $events);
        $this->assertInstanceOf(SseEvent::class, $events[0]);
        $this->assertSame('hello', $events[0]->getData());

        $parser = new StreamParser();
        $parser->push("HTTP/1.1 200 OK\r\nTransfer-Encoding: chunked\r\n\r\n");
        $events = $parser->push("3\r\nabc\r\n2\r\nde\r\n0\r\n\r\n");
        $this->assertSame('abcde', implode('', array_map('strval', $events)));
        $this->assertTrue($parser->isComplete());
    }

    public function testSseStream(): void
    {
        $this->bindSwooleEventLoop();
        $events = [];
        $this->runInCoroutine(function () use (&$events): void {
            $client = new HttpClient();
            $client->request(static::$baseUrl . '/sse', [
                'stream' => function ($event) use (&$events): void {
                    $events[] = $event;
                },
            ]);
            for ($i = 0; $i < 300 && count($events) < 3; ++$i) {
                Coroutine::sleep(0.01);
            }
            $client->close();
        });

        $sseEvents = array_values(array_filter($events, fn($event) => $event instanceof SseEvent));
        $this->assertCount(3, $sseEvents);
        $this->assertSame(['hello-1', 'hello-2', 'hello-3'], array_map(
            fn(SseEvent $event) => $event->getData(),
            $sseEvents
        ));
    }

    public function testStreamRedirectSavesCookieAndDeliversOnlyFinalBody(): void
    {
        $this->bindSwooleEventLoop();
        $events = [];
        $this->runInCoroutine(function () use (&$events): void {
            $client = new HttpClient(['cookies' => true]);
            $response = $client->request(static::$baseUrl . '/stream-cookie-redirect', [
                'allow_redirects' => true,
                'stream' => function ($event) use (&$events): void {
                    if ($event instanceof SseEvent) {
                        $events[] = $event->getData();
                    } elseif (is_string($event)) {
                        $events[] = $event;
                    }
                },
            ]);
            self::assertSame(200, $response->getStatusCode());
            for ($i = 0; $i < 200 && $events === []; ++$i) {
                Coroutine::sleep(0.01);
            }
        });

        self::assertSame(['sid=stream'], $events);

        $normal = (new HttpClient(['cookies' => true]))->get(static::$baseUrl . '/cookie-redirect', [
            'allow_redirects' => true,
        ]);
        self::assertSame('sid=normal', (string)$normal->getBody());
    }

    public function testChunkedStream(): void
    {
        $this->bindSwooleEventLoop();
        $chunks = [];
        $this->runInCoroutine(function () use (&$chunks): void {
            $client = new HttpClient();
            $client->request(static::$baseUrl . '/chunked', [
                'stream' => function ($event) use (&$chunks): void {
                    if (is_string($event)) {
                        $chunks[] = $event;
                    }
                },
            ]);
            for ($i = 0; $i < 300 && count($chunks) < 2; ++$i) {
                Coroutine::sleep(0.01);
            }
            $client->close();
        });

        $this->assertSame(['chunk-1', 'chunk-2'], $chunks);
    }

    private function checkCoroutineResponses(): void
    {
        $client = new HttpClient();
        $expired = null;
        // 用 Channel 等子协程结束，不能依赖 /chunked 的耗时来“顺便”等到超时
        $finished = new Channel(1);
        $task = Runtime::getCoroutine()->create(function () use ($client, &$expired, $finished): void {
            try {
                $client->get(static::$baseUrl . '/slow', ['timeout' => 0.05]);
            } catch (RuntimeException $e) {
                $expired = $e->getMessage();
            } finally {
                $finished->push(true);
            }
        });
        self::assertNull($expired, 'The first request must yield before its timeout');
        $response = $client->get(static::$baseUrl . '/chunked');
        self::assertSame('chunk-1chunk-2', (string)$response->getBody());
        self::assertNotFalse($finished->pop(2), '慢请求必须在超时后结束');
        self::assertStringContainsString('timed out', (string)$expired);
        self::assertNull($client->getClient());
        self::assertSame('hello', (string)$client->get(static::$baseUrl . '/close-body')->getBody());
        self::assertSame('', (string)$client->head(static::$baseUrl . '/head')->getBody());
        self::assertSame('redirected', (string)$client->get(static::$baseUrl . '/redirect', [
            'allow_redirects' => true,
        ])->getBody());

        $custom = new class extends Protocol {
            public function unpack(string $data): Response
            {
                throw new UnexpectedValueException('Custom decoder failed');
            }
        };
        try {
            $client->get(static::$baseUrl . '/raw', ['protocol' => $custom::class]);
            self::fail('Expected the decoder exception in the requesting coroutine');
        } catch (UnexpectedValueException $e) {
            self::assertSame('Custom decoder failed', $e->getMessage());
        }
        $passthrough = new class extends Protocol {
        };
        self::assertSame('redirected', (string)$client->get(static::$baseUrl . '/target', [
            'protocol' => $passthrough::class,
        ])->getBody());
        try {
            $client->get(static::$baseUrl . '/truncated');
            self::fail('Expected truncated HTTP response');
        } catch (RuntimeException $e) {
            self::assertSame('Truncated HTTP response', $e->getMessage());
        }

        try {
            $client->get(static::$baseUrl . '/trickle', ['timeout' => 0.08]);
            self::fail('Fragment arrivals must not extend the total response deadline');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('timed out', $e->getMessage());
        }
        Runtime::getTimer()->after(60, fn() => $client->close());
        try {
            $client->get(static::$baseUrl . '/slow');
            self::fail('Explicit close must interrupt a close-delimited response');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('HTTP response read failed', $e->getMessage());
        }
    }
}
