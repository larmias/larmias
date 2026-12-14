<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Contracts\Protocol\ProtocolException;
use Larmias\Contracts\ProtocolInterface;
use Larmias\Engine\Swoole\Http\Connection as HttpConnection;
use Larmias\Engine\Swoole\Tcp\Connection as TcpConnection;
use Larmias\Engine\Swoole\Udp\Connection as UdpConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\Coroutine\Server\Connection as SwooleTcpConnection;
use Swoole\Coroutine\Socket;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ConnectionTest extends TestCase
{
    public function testTcpConnectionSendWithoutProtocol(): void
    {
        $raw = $this->createMock(SwooleTcpConnection::class);
        $raw->expects(self::once())->method('send')->with('hello')->willReturn(5);

        $connection = new TcpConnection(7, $raw);
        self::assertSame(5, $connection->send('hello'));
        self::assertSame(7, $connection->getId());
        self::assertSame($raw, $connection->getRawConnection());
    }

    public function testTcpConnectionSendWithProtocol(): void
    {
        $raw = $this->createMock(SwooleTcpConnection::class);
        $raw->expects(self::once())->method('send')->with('PACKED:hello')->willReturn(12);

        $connection = new TcpConnection(1, $raw);
        $protocol = new class implements ProtocolInterface {
            public function pack(mixed $data): string
            {
                return 'PACKED:' . $data;
            }

            public function unpack(string $data): mixed
            {
                return $data;
            }

            public function input(mixed $data): int
            {
                return strlen((string) $data);
            }
        };
        $connection->setOptions(['protocol' => $protocol]);
        self::assertSame(12, $connection->send('hello'));
    }

    public function testTcpConnectionCloseIsIdempotent(): void
    {
        $raw = $this->createMock(SwooleTcpConnection::class);
        $raw->expects(self::once())->method('close')->willReturn(true);

        $connection = new TcpConnection(1, $raw);
        self::assertTrue($connection->close());
        self::assertTrue($connection->close());
    }

    public function testUdpConnectionSendUsesPeer(): void
    {
        $socket = $this->createMock(Socket::class);
        $socket->expects(self::once())
            ->method('sendto')
            ->with('127.0.0.1', 9000, 'packet')
            ->willReturn(6);

        $connection = new UdpConnection($socket, ['address' => '127.0.0.1', 'port' => 9000]);
        self::assertSame(6, $connection->send('packet'));
        self::assertTrue($connection->close());
        self::assertNull($connection->recv());
        self::assertSame($socket, $connection->getRawConnection());
    }

    public function testHttpConnectionCloseAndFd(): void
    {
        $socket = $this->createMock(Socket::class);
        $socket->method('isClosed')->willReturn(false);
        $socket->expects(self::once())->method('close')->willReturn(true);
        $socket->fd = 123;

        $connection = new HttpConnection($socket);
        self::assertSame(123, $connection->getId());
        self::assertSame(123, $connection->getFd());
        self::assertNull($connection->recv());
        self::assertFalse($connection->send('x'));

        $closed = false;
        $connection->onClose = function ($conn) use (&$closed) {
            $closed = true;
        };
        self::assertTrue($connection->close());
        self::assertTrue($closed);
    }

    public function testHttpConnectionCloseSkipsWhenAlreadyClosed(): void
    {
        $socket = $this->createMock(Socket::class);
        $socket->method('isClosed')->willReturn(true);
        $socket->expects(self::never())->method('close');

        $connection = new HttpConnection($socket);
        self::assertTrue($connection->close());
    }

    public function testTcpConnectionProtocolErrorClosesChannelAndReports(): void
    {
        $result = [];
        \Swoole\Coroutine\run(function () use (&$result) {
            $raw = $this->createMock(SwooleTcpConnection::class);
            $raw->method('recv')->willReturn('abcdef');
            $raw->method('close')->willReturn(true);

            $protocol = new class implements ProtocolInterface {
                public function pack(mixed $data): string
                {
                    return (string)$data;
                }

                public function unpack(string $data): mixed
                {
                    return $data;
                }

                public function input(mixed $data): int
                {
                    return 8;
                }
            };

            $connection = new TcpConnection(1, $raw);
            $connection->setOptions(['protocol' => $protocol, 'max_package_size' => 4]);
            $connection->onError = function ($e) use (&$result) {
                $result['error'] = $e;
            };

            $connection->startCoRecv();
            \Swoole\Coroutine::sleep(0.01);
            $result['data'] = $connection->recv();
        });

        self::assertInstanceOf(ProtocolException::class, $result['error'] ?? null);
        self::assertFalse($result['data']);
    }
}
