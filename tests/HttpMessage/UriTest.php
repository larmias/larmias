<?php

declare(strict_types=1);

namespace LarmiasTest\HttpMessage;

use Larmias\Http\Message\Uri;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class UriTest extends TestCase
{
    public function testUriWithHttpScheme(): void
    {
        $uri = new Uri('https://example.com:8080/path?query=value#fragment');

        $this->assertEquals('https', $uri->getScheme());
        $this->assertEquals('example.com:8080', $uri->getAuthority());
        $this->assertEquals('', $uri->getUserInfo());
        $this->assertEquals('example.com', $uri->getHost());
        $this->assertEquals(8080, $uri->getPort());
        $this->assertEquals('/path', $uri->getPath());
        $this->assertEquals('query=value', $uri->getQuery());
        $this->assertEquals('fragment', $uri->getFragment());
        $this->assertEquals('https://example.com:8080/path?query=value#fragment', (string) $uri);
    }

    public function testUriWithUserInfo(): void
    {
        $uri = new Uri('http://user:pass@example.com');

        $this->assertEquals('http', $uri->getScheme());
        $this->assertEquals('user:pass@example.com', $uri->getAuthority());
        $this->assertEquals('user:pass', $uri->getUserInfo());
        $this->assertEquals('example.com', $uri->getHost());
        $this->assertNull($uri->getPort());
        $this->assertEquals('', $uri->getPath());
        $this->assertEquals('', $uri->getQuery());
        $this->assertEquals('', $uri->getFragment());
        $this->assertEquals('http://user:pass@example.com', (string) $uri);
    }

    public function testWithHostNormalization(): void
    {
        $uri = new Uri();
        $newUri = $uri->withHost('EXAMPLE.COM');
        $this->assertEquals('example.com', $newUri->getHost());
    }

    public function testWithPort(): void
    {
        $uri = new Uri('http://example.com');
        $newUri = $uri->withPort(8080);

        $this->assertNull($uri->getPort());
        $this->assertEquals(8080, $newUri->getPort());
        $this->assertEquals('http://example.com:8080', (string) $newUri);
    }

    public function testWithPath(): void
    {
        $uri = new Uri('http://example.com');
        $newUri = $uri->withPath('/newpath');

        $this->assertEquals('', $uri->getPath());
        $this->assertEquals('/newpath', $newUri->getPath());
        $this->assertEquals('http://example.com/newpath', (string) $newUri);
    }

    public function testImmutableOperations(): void
    {
        $uri = new Uri('http://example.com');

        $newUri = $uri
            ->withScheme('https')
            ->withHost('newhost.com')
            ->withPort(8080)
            ->withPath('/path')
            ->withQuery('q=test')
            ->withFragment('frag');

        $this->assertEquals('http://example.com', (string) $uri);
        $this->assertEquals('https://newhost.com:8080/path?q=test#frag', (string) $newUri);
    }
}
