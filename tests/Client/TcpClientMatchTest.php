<?php

declare(strict_types=1);

namespace LarmiasTest\Client;

use Larmias\Client\Constants;
use Larmias\Client\TcpClient;
use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Testing\Traits\StartsLocalServer;
use LarmiasTest\TestCase;
use PHPUnit\Framework\Attributes\Group;
use RuntimeException;

/**
 * 依赖本地“推送 + 响应”服务的匹配器测试，需在 swoole / workerman 引擎进程中运行。
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class TcpClientMatchTest extends TestCase
{
    use StartsLocalServer;

    protected static ?string $testServerScript = __DIR__ . '/server/correlate_server_2000.php';

    public static function setUpBeforeClass(): void
    {
        if (static::disableTestServersInEngine()) {
            return;
        }
        static::startTestServer();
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

    public function testMatchSkipsPushFrame(): void
    {
        $client = $this->makeClient();
        $pushed = [];
        $client->on(Constants::EVENT_DATA, function (mixed $frame) use (&$pushed): void {
            $pushed[] = $frame;
        });

        self::assertNotFalse($client->send('req-1'));
        $frame = $client->recv(['match' => static fn(mixed $item): bool => str_starts_with((string)$item, 'resp:')]);

        self::assertSame('resp:req-1', $frame);
        self::assertSame(['push:req-1'], $pushed);
        $client->close();
    }

    public function testWithoutMatchKeepsFifoOrder(): void
    {
        $client = $this->makeClient();

        self::assertNotFalse($client->send('req-2'));

        // 不传 match 时保持原有语义：按到达顺序返回
        self::assertSame('push:req-2', $client->recv());
        self::assertSame('resp:req-2', $client->recv());
        $client->close();
    }

    public function testMatcherFailureIsTreatedAsNoMatch(): void
    {
        $client = $this->makeClient();
        $pushed = [];
        $client->on(Constants::EVENT_DATA, function (mixed $frame) use (&$pushed): void {
            $pushed[] = $frame;
        });

        self::assertNotFalse($client->send('req-3'));
        $attempt = 0;
        $frame = $client->recv([
            'match' => static function (mixed $item) use (&$attempt): bool {
                if (++$attempt === 1) {
                    // 匹配器异常按“不匹配”处理，帧照常交给事件订阅方
                    throw new RuntimeException('matcher boom');
                }
                return str_starts_with((string)$item, 'resp:');
            },
        ]);

        self::assertSame('resp:req-3', $frame);
        self::assertSame(['push:req-3'], $pushed);
        $client->close();
    }

    public function testInvalidMatcherIsRejected(): void
    {
        $client = $this->makeClient();

        $this->expectException(RuntimeException::class);
        $client->recv(['match' => 'not-a-callable']);
    }

    private function makeClient(): TcpClient
    {
        $client = new TcpClient([
            'port' => static::serverPort(),
            'protocol' => FrameProtocol::class,
            'recv_timeout' => 2,
        ]);
        $client->connect();

        return $client;
    }
}
