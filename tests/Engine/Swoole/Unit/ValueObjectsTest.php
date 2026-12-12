<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Engine\Swoole\Client\Http\Response as HttpResponse;
use Larmias\Engine\Swoole\Constants;
use Larmias\Engine\Swoole\WebSocket\Frame;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Swoole\WebSocket\Frame as SwooleFrame;

if (! class_exists(SwooleFrame::class)) {
    require_once dirname(__DIR__, 3) . '/vendor/swoole/ide-helper/src/swoole/Swoole/WebSocket/Frame.php';
}

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ValueObjectsTest extends TestCase
{
    public function testConstants(): void
    {
        self::assertSame(0, Constants::STATUS_NORMAL);
        self::assertSame(101, Constants::STATUS_STOP);
        self::assertSame(102, Constants::STATUS_RELOAD);
        self::assertSame(0, Constants::EXIT_CODE_NORMAL);
        self::assertSame(103, Constants::EXIT_CODE_FAIL);
    }

    public function testHttpClientResponse(): void
    {
        $response = new HttpResponse(200, ['content-type' => ['text/plain']], 'body', '2.0');
        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['content-type' => ['text/plain']], $response->getHeaders());
        self::assertSame('body', $response->getBody());
        self::assertSame('2.0', $response->getVersion());
    }

    public function testHttpClientResponseDefaults(): void
    {
        $response = new HttpResponse(404, [], null);
        self::assertSame(404, $response->getStatusCode());
        self::assertNull($response->getBody());
        self::assertSame('1.1', $response->getVersion());
    }

    public function testFrameFromSwooleFrame(): void
    {
        $swooleFrame = new SwooleFrame();
        $swooleFrame->fd = 12;
        $swooleFrame->data = 'hello';
        $swooleFrame->opcode = 1;
        $swooleFrame->finish = true;

        $frame = Frame::from($swooleFrame);
        self::assertSame(12, $frame->getFd());
        self::assertSame('hello', $frame->getData());
        self::assertSame(1, $frame->getOpcode());
        self::assertTrue($frame->isFinish());
    }

    public function testFrameConstructor(): void
    {
        $frame = new Frame(5, ['k' => 'v'], 2, false);
        self::assertSame(5, $frame->getFd());
        self::assertSame(['k' => 'v'], $frame->getData());
        self::assertSame(2, $frame->getOpcode());
        self::assertFalse($frame->isFinish());
    }
}
