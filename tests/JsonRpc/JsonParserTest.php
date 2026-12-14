<?php

declare(strict_types=1);

namespace LarmiasTest\JsonRpc;

use Larmias\JsonRpc\ErrorCode;
use Larmias\JsonRpc\Exceptions\JsonRpcException;
use Larmias\JsonRpc\JsonParser;
use Larmias\JsonRpc\Message\Error;
use Larmias\JsonRpc\Message\Request;
use Larmias\JsonRpc\Message\Response;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

use function json_decode;

/**
 * @internal
 */
#[Group('unit')]
#[CoversNothing]
class JsonParserTest extends TestCase
{
    private JsonParser $parser;

    protected function setUp(): void
    {
        $this->parser = new JsonParser();
    }

    public function testRequestRoundTrip(): void
    {
        $json = $this->parser->encodeRequest(new Request('A@b', [1, 'x'], '2.0', 'req-1'));
        $request = $this->parser->decodeRequest($json);

        $this->assertSame('A@b', $request->getMethod());
        $this->assertSame([1, 'x'], $request->getParams());
        $this->assertSame('req-1', $request->getId());
        $this->assertFalse($request->isNotification());
    }

    public function testDecodeRequestWithoutParamsAndIdIsNotification(): void
    {
        $request = $this->parser->decodeRequest('{"jsonrpc":"2.0","method":"A@b"}');

        $this->assertSame([], $request->getParams());
        $this->assertNull($request->getId());
        $this->assertTrue($request->isNotification());
    }

    public function testDecodeRequestWithNullIdIsNotNotification(): void
    {
        $request = $this->parser->decodeRequest('{"jsonrpc":"2.0","id":null,"method":"A@b"}');

        $this->assertFalse($request->isNotification());
    }

    public function testDecodeRequestAcceptsIntegerId(): void
    {
        $request = $this->parser->decodeRequest('{"jsonrpc":"2.0","id":7,"method":"A@b","params":[]}');

        $this->assertSame(7, $request->getId());
    }

    public function testDecodeRequestRejectsMissingMethod(): void
    {
        $this->expectException(JsonRpcException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_REQUEST);

        $this->parser->decodeRequest('{"jsonrpc":"2.0"}');
    }

    public function testDecodeRequestRejectsBatch(): void
    {
        $this->expectException(JsonRpcException::class);
        $this->expectExceptionCode(ErrorCode::INVALID_REQUEST);

        $this->parser->decodeRequest('[{"jsonrpc":"2.0","id":1,"method":"A@b"}]');
    }

    public function testDecodeRequestRejectsInvalidJson(): void
    {
        $this->expectException(JsonRpcException::class);
        $this->expectExceptionCode(ErrorCode::PARSE_ERROR);

        $this->parser->decodeRequest('{');
    }

    public function testDecodeResponseWithIntegerId(): void
    {
        $response = $this->parser->decodeResponse('{"jsonrpc":"2.0","id":3,"result":{"ok":true}}');

        $this->assertSame(3, $response->getId());
        $this->assertSame(['ok' => true], $response->getResult());
        $this->assertNull($response->getError());
    }

    public function testDecodeResponseError(): void
    {
        $response = $this->parser->decodeResponse('{"jsonrpc":"2.0","id":"x","error":{"code":-32601,"message":"missing","data":{"a":1}}}');

        $this->assertSame('x', $response->getId());
        $this->assertNotNull($response->getError());
        $this->assertSame(-32601, $response->getError()->getCode());
        $this->assertSame('missing', $response->getError()->getMessage());
        $this->assertSame(['a' => 1], $response->getError()->getData());
    }

    public function testDecodeResponseRequiresResultOrError(): void
    {
        $this->expectException(JsonRpcException::class);

        $this->parser->decodeResponse('{"jsonrpc":"2.0","id":1}');
    }

    public function testEncodeResponseUsesErrorWhenPresent(): void
    {
        $json = $this->parser->encodeResponse(new Response(result: 'ignored', error: new Error(-32601, 'no'), id: 2));
        $data = json_decode($json, true);

        $this->assertSame(-32601, $data['error']['code']);
        $this->assertArrayNotHasKey('result', $data);
        $this->assertSame(2, $data['id']);
    }

    public function testEncodeNotificationOmitsId(): void
    {
        $request = new Request('A@b');
        $request->setHasId(false);

        $data = json_decode($this->parser->encodeRequest($request), true);

        $this->assertArrayNotHasKey('id', $data);
        $this->assertArrayNotHasKey('id', $request->jsonSerialize());
    }

    public function testDecodeInvalidParamsKeepsRequestId(): void
    {
        try {
            $this->parser->decodeRequest('{"jsonrpc":"2.0","id":3,"method":"A@b","params":"x"}');
            $this->fail('Expected JsonRpcException');
        } catch (JsonRpcException $e) {
            $this->assertSame(ErrorCode::INVALID_PARAMS, $e->getCode());
            $this->assertSame(3, $e->requestId);
        }
    }
}
