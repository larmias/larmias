<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use BadMethodCallException;
use Larmias\Http\Message\Cookie;
use Larmias\Http\Message\ServerResponse;
use Larmias\HttpServer\Contracts\ResponseInterface;
use Larmias\HttpServer\Message\Response;
use LarmiasTest\HttpServer\Stub\MemoryContext;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface as PsrResponseInterface;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ResponseTest extends TestCase
{
    protected MemoryContext $context;

    protected function setUp(): void
    {
        MemoryContext::reset();
        $this->context = new MemoryContext();
    }

    public function testImplementsInterfaces(): void
    {
        $response = $this->makeResponse();
        self::assertInstanceOf(PsrResponseInterface::class, $response);
        self::assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testJson(): void
    {
        $response = $this->makeResponse()->json(['name' => 'larmias']);
        self::assertSame('application/json; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('{"name":"larmias"}', (string) $response->getBody());
    }

    public function testJsonWithCustomCharset(): void
    {
        $response = $this->makeResponse()->json(['a' => 1], 'gbk');
        self::assertSame('application/json; charset=gbk', $response->getHeaderLine('Content-Type'));
    }

    public function testJsonPassesThroughString(): void
    {
        $response = $this->makeResponse()->json('{"raw":true}');
        self::assertSame('{"raw":true}', (string) $response->getBody());
    }

    public function testXml(): void
    {
        $response = $this->makeResponse()->xml(['name' => 'larmias'], 'user');
        self::assertSame('application/xml; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertStringContainsString('larmias', (string) $response->getBody());
    }

    public function testRaw(): void
    {
        $response = $this->makeResponse()->raw('hello');
        self::assertSame('text/plain; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('hello', (string) $response->getBody());
    }

    public function testHtml(): void
    {
        $response = $this->makeResponse()->html('<h1>hi</h1>');
        self::assertSame('text/html; charset=utf-8', $response->getHeaderLine('Content-Type'));
        self::assertSame('<h1>hi</h1>', (string) $response->getBody());
    }

    public function testRedirect(): void
    {
        $response = $this->makeResponse()->redirect('/login', 301);
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
    }

    public function testRedirectDefaultsTo302(): void
    {
        $response = $this->makeResponse()->redirect('/home');
        self::assertSame(302, $response->getStatusCode());
    }

    public function testDownloadEscapesHeaderFilename(): void
    {
        $response = $this->makeResponse()->download(__FILE__, "report\".txt\r\nignored");

        self::assertSame(
            'attachment; filename="report\\".txtignored"; filename*=UTF-8\'\'report%22.txtignored',
            $response->getHeaderLine('content-disposition')
        );
    }

    public function testDownloadFallsBackToBasenameWhenNameIsOnlyNewLines(): void
    {
        $response = $this->makeResponse()->download(__FILE__, "\r\n");

        self::assertStringContainsString(
            'filename="' . basename(__FILE__) . '"',
            $response->getHeaderLine('content-disposition')
        );
    }

    public function testWithStatusAndHeadersAreImmutable(): void
    {
        $original = $this->makeResponse();
        $modified = $original->withStatus(404)->withHeader('X-Test', 'yes');

        self::assertSame(200, $original->getStatusCode());
        self::assertFalse($original->hasHeader('X-Test'));
        self::assertSame(404, $modified->getStatusCode());
        self::assertSame('yes', $modified->getHeaderLine('X-Test'));
    }

    public function testWithCookie(): void
    {
        $response = $this->makeResponse();
        $new = $response->withCookie(new Cookie('token', 'abc'));
        self::assertInstanceOf(ResponseInterface::class, $new);
        self::assertCount(1, $new->getCookies());
    }

    public function testSseCreatesResponseWithEmitter(): void
    {
        $response = $this->makeResponse();
        self::assertNull($response->getSseEmitter());

        $sseResponse = $response->sse(function ($handler) {
        });
        self::assertNotNull($sseResponse->getSseEmitter());
        self::assertNull($response->getSseEmitter()); // 原对象不受影响
    }

    public function testWithHeaderPreservesSseEmitter(): void
    {
        $sseResponse = $this->makeResponse()->sse(function ($handler) {
        });
        $emitter = $sseResponse->getSseEmitter();

        $modified = $sseResponse->withHeader('X-Trace-Id', 'trace-1')->withStatus(201);

        self::assertSame($emitter, $modified->getSseEmitter());
        self::assertSame('trace-1', $modified->getHeaderLine('X-Trace-Id'));
        self::assertSame(201, $modified->getStatusCode());
    }

    public function testGetResponseFallsBackToContext(): void
    {
        $serverResponse = new ServerResponse(201);
        $this->context->set(PsrResponseInterface::class, $serverResponse);
        $response = new Response($this->context);

        self::assertSame(201, $response->getStatusCode());
    }

    public function testWriteReturnsFalseForNonChunkableResponse(): void
    {
        $response = $this->makeResponse(new \Larmias\Http\Message\Response());
        self::assertFalse($response->write('data'));
    }

    public function testUnknownMethodThrowsBadMethodCallException(): void
    {
        $response = $this->makeResponse();
        $this->expectException(BadMethodCallException::class);
        // @phpstan-ignore-next-line
        $response->noSuchMethod();
    }

    protected function makeResponse(?PsrResponseInterface $response = null): Response
    {
        $response ??= new ServerResponse();
        return new Response($this->context, $response);
    }
}
