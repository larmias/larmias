<?php

declare(strict_types=1);

namespace LarmiasTest\HttpMessage;

use DateTimeImmutable;
use InvalidArgumentException;
use Larmias\Http\Message\Cookie;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CookieTest extends TestCase
{
    public function testBasicCookieString(): void
    {
        $cookie = new Cookie('session_id', 'abc123', 0, '/', 'example.com', true, true, false, Cookie::SAMESITE_LAX);

        $string = (string) $cookie;
        $this->assertStringStartsWith('session_id=abc123', $string);
        $this->assertStringContainsString('; path=/', $string);
        $this->assertStringContainsString('; domain=example.com', $string);
        $this->assertStringContainsString('; secure', $string);
        $this->assertStringContainsString('; httponly', $string);
        $this->assertStringContainsString('; samesite=lax', $string);
    }

    public function testRawValueIsNotEncoded(): void
    {
        $cookie = new Cookie('token', 'a/b+c', raw: true);

        $this->assertStringStartsWith('token=a/b+c', (string) $cookie);
        $this->assertSame('a/b+c', $cookie->getValue());
    }

    public function testEncodedValue(): void
    {
        $cookie = new Cookie('token', 'a b/c');

        $this->assertStringStartsWith('token=a%20b%2Fc', (string) $cookie);
    }

    public function testExpirationAndClearing(): void
    {
        $sessionCookie = new Cookie('x', 'v');
        $this->assertFalse($sessionCookie->isCleared());
        $this->assertSame(0, $sessionCookie->getMaxAge());

        $expired = new Cookie('x', 'v', time() - 60);
        $this->assertTrue($expired->isCleared());
        $this->assertLessThan(0, $expired->getMaxAge());

        $future = new Cookie('x', 'v', new DateTimeImmutable('+1 hour'));
        $this->assertGreaterThan(3500, $future->getMaxAge());
        $this->assertStringContainsString('; expires=', (string) $future);
    }

    public function testEmptyValueGeneratesDeletionString(): void
    {
        $cookie = new Cookie('x', '');

        $this->assertStringContainsString('deleted;', (string) $cookie);
        $this->assertStringContainsString('max-age=-31536001', (string) $cookie);
    }

    public function testInvalidNameThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Cookie('bad name');
    }

    public function testInvalidSameSiteThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Cookie('x', 'v', sameSite: 'invalid');
    }

    public function testInvalidExpirationThrows(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new Cookie('x', 'v', 'not-a-date');
    }
}
