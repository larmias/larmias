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

    public function testDataLinesNormalizeLineEndings(): void
    {
        self::assertSame(
            "data: a\ndata: b\ndata: c\n\n",
            ServerSentEvents::make(['data' => "a\r\nb\rc"])->toString()
        );
    }

    public function testCommentLinesArePrefixedIndividually(): void
    {
        self::assertSame(
            ": first\n: second\n\n",
            ServerSentEvents::make(['comment' => "first\nsecond"])->toString()
        );
    }

    public function testArrayDataIsEncodedAsJson(): void
    {
        $sse = ServerSentEvents::make(['data' => ['a' => 1, 'name' => 'larmias']]);
        self::assertSame("data: {\"a\":1,\"name\":\"larmias\"}\n\n", $sse->toString());
    }

    public function testInvalidUtf8ArrayDataStillProducesPayload(): void
    {
        $sse = ServerSentEvents::make(['data' => ['x' => "\xB1\x31"]]);
        self::assertStringContainsString('data: {"x":"', $sse->toString());
        self::assertStringContainsString('1"}', $sse->toString());
    }

    public function testFieldValuesCannotInjectNewLines(): void
    {
        self::assertSame(
            "event: ab\nid: 12\nretry: 3000ignored\n\n",
            ServerSentEvents::make([
                'event' => "a\nb",
                'id' => "1\r\n2",
                'retry' => "3000\nignored",
            ])->toString()
        );
    }
}
