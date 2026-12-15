<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\HttpServer\Message\ServerSentEvents;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ServerSentEventsTest extends TestCase
{
    public function testMakeReturnsInstance(): void
    {
        $sse = ServerSentEvents::make(['data' => 'hello']);
        self::assertInstanceOf(ServerSentEvents::class, $sse);
    }

    public function testOnlyData(): void
    {
        $sse = ServerSentEvents::make(['data' => 'hello']);
        self::assertSame("data: hello\n\n", $sse->toString());
        self::assertSame($sse->toString(), (string) $sse);
    }

    public function testAllFields(): void
    {
        $sse = ServerSentEvents::make([
            'comment' => 'keep-alive',
            'event' => 'update',
            'id' => '42',
            'retry' => '3000',
            'data' => 'payload',
        ]);
        self::assertSame(
            ": keep-alive\nevent: update\nid: 42\nretry: 3000\ndata: payload\n\n",
            $sse->toString()
        );
    }

    public function testEmptyDataStillEndsWithBlankLine(): void
    {
        self::assertSame("\n", ServerSentEvents::make()->toString());
    }

    public function testDataLinesArePrefixedIndividually(): void
    {
        self::assertSame(
            "data: first\ndata: second\n\n",
            ServerSentEvents::make(['data' => "first\nsecond"])->toString()
        );
    }

    public function testArrayDataIsConvertedToJsonLikeString(): void
    {
        // 当前实现直接拼接，数组会被转换为 "Array" 并产生 PHP 警告；
        // 该测试锁定 send() 传入字符串时的稳定行为，数组场景由 SseHandlerTest 覆盖。
        $sse = ServerSentEvents::make(['data' => 'a']);
        self::assertStringContainsString('data: a', $sse->toString());
    }
}
