<?php

declare(strict_types=1);

namespace LarmiasTest\HttpServer;

use Larmias\Contracts\Http\ResponseInterface as HttpResponseInterface;
use Larmias\Http\Message\Cookie;
use Larmias\Http\Message\ServerResponse;
use Larmias\Http\Message\Stream\FileStream;
use Larmias\HttpServer\ResponseEmitter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ResponseEmitterTest extends TestCase
{
    public function testFileResponseSendsCookiesBeforeTheFile(): void
    {
        $psrResponse = (new ServerResponse())
            ->withCookie(new Cookie('token', 'abc'))
            ->withBody(new FileStream(__FILE__));
        $response = $this->createMock(HttpResponseInterface::class);
        $response->method('withHeaders')->willReturnSelf();
        $response->method('status')->willReturnSelf();
        $response->expects(self::once())
            ->method('cookie')
            ->with('token', 'abc', 0, '/', '', false, true, null)
            ->willReturnSelf();
        $response->expects(self::once())->method('sendFile')->with(__FILE__);
        $response->expects(self::never())->method('end');

        (new ResponseEmitter())->emit($psrResponse, $response);
    }

    public function testHeadFileResponseDoesNotSendTheFileBody(): void
    {
        $psrResponse = (new ServerResponse())->withBody(new FileStream(__FILE__));
        $response = $this->createMock(HttpResponseInterface::class);
        $response->method('withHeaders')->willReturnSelf();
        $response->method('status')->willReturnSelf();
        $response->expects(self::never())->method('sendFile');
        $response->expects(self::once())->method('end')->with('');

        (new ResponseEmitter())->emit($psrResponse, $response, false);
    }
}
