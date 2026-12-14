<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Swoole\Unit;

use Larmias\Contracts\Client\Http\ClientException;
use Larmias\Engine\Swoole\Client\Http\ClientFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('engine')]
class ClientFactoryTest extends TestCase
{
    public function testRejectsInvalidUrl(): void
    {
        $factory = new ClientFactory();

        $this->expectException(ClientException::class);
        $factory->make('http://');
    }

    public function testRejectsUnsupportedScheme(): void
    {
        $factory = new ClientFactory();

        $this->expectException(ClientException::class);
        $factory->make('ftp://example.com/path');
    }

    public function testMakesHttpAndHttpsClients(): void
    {
        $factory = new ClientFactory();

        \Swoole\Coroutine\run(function () use ($factory) {
            self::assertInstanceOf(
                \Larmias\Engine\Swoole\Client\Http\Client::class,
                $factory->make('http://example.com')
            );
            self::assertInstanceOf(
                \Larmias\Engine\Swoole\Client\Http\Client::class,
                $factory->make('https://example.com:8443/path')
            );
        });
    }
}
