<?php

declare(strict_types=1);

namespace LarmiasTest\Session;

use InvalidArgumentException;
use Larmias\Codec\Packer\PhpSerializerPacker;
use Larmias\Config\Config;
use Larmias\Contracts\ContainerInterface;
use Larmias\Session\Session;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use SessionHandlerInterface;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SessionUnitTest extends TestCase
{
    public function testSessionDataOperations(): void
    {
        $session = $this->makeSession();

        $this->assertTrue($session->set('user.name', 'larmias'));
        $this->assertSame('larmias', $session->get('user.name'));
        $this->assertTrue($session->has('user.name'));
        $this->assertSame('fallback', $session->get('missing', 'fallback'));

        $session->push('items', 'a');
        $session->push('items', 'b');
        $this->assertSame(['a', 'b'], $session->get('items'));

        $this->assertSame('larmias', $session->pull('user.name'));
        $this->assertFalse($session->has('user.name'));
        $this->assertTrue($session->delete('items'));
        $this->assertSame(['user' => []], $session->all());
    }

    public function testPushReplacesScalarValue(): void
    {
        $session = $this->makeSession();
        $session->set('items', 'scalar');

        $this->assertTrue($session->push('items', 'first'));
        $this->assertSame(['first'], $session->get('items'));
    }

    public function testStartIgnoresNonArrayPayload(): void
    {
        $handler = new ArraySessionHandler();
        $handler->data['fixed-id'] = serialize('not-an-array');
        $session = $this->makeSession($handler);
        $session->setId('fixed-id');

        $this->assertTrue($session->start());
        $this->assertSame([], $session->all());
        $this->assertTrue($session->isStarted());
    }

    public function testStartAndSaveRoundTrip(): void
    {
        $handler = new ArraySessionHandler();
        $first = $this->makeSession($handler);
        $first->start();
        $first->set('token', 'abc');
        $this->assertTrue($first->save());
        $this->assertFalse($first->isStarted());

        $second = $this->makeSession($handler);
        $second->setId($first->getId());
        $second->start();
        $this->assertSame('abc', $second->get('token'));
    }

    public function testSaveEmptyDataDestroysSession(): void
    {
        $handler = new ArraySessionHandler();
        $handler->data['fixed-id'] = serialize(['a' => 1]);
        $session = $this->makeSession($handler);
        $session->setId('fixed-id');
        $session->start();
        $session->clear();

        $this->assertTrue($session->save());
        $this->assertArrayNotHasKey('fixed-id', $handler->data);
    }

    public function testRegenerateWithDestroy(): void
    {
        $handler = new ArraySessionHandler();
        $handler->data['old-id'] = serialize(['a' => 1]);
        $session = $this->makeSession($handler);
        $session->setId('old-id');
        $session->regenerate(true);

        $this->assertArrayNotHasKey('old-id', $handler->data);
        $this->assertNotSame('old-id', $session->getId());
    }

    public function testValidId(): void
    {
        $session = $this->makeSession();

        $this->assertTrue($session->validId('813ae23d1183fe548d4e3474c22883a2'));
        $this->assertFalse($session->validId('short'));
        $this->assertFalse($session->validId(str_repeat('!', 32)));
        $this->assertFalse($session->validId(null));
        $this->assertSame(32, strlen($session->generateSessionId()));
    }

    public function testMissingHandlerConfigThrows(): void
    {
        $config = new Config(['session' => [
            'default' => 'missing',
            'name' => 'SID',
            'packer' => PhpSerializerPacker::class,
            'handlers' => [],
        ]]);
        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturn(new PhpSerializerPacker());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Session handler [missing] is not configured.');

        new Session($container, $config);
    }

    private function makeSession(?SessionHandlerInterface $handler = null): Session
    {
        $handler ??= new ArraySessionHandler();
        $config = new Config(['session' => [
            'default' => 'array',
            'name' => 'TESTSID',
            'packer' => PhpSerializerPacker::class,
            'handlers' => ['array' => ['handler' => ArraySessionHandler::class]],
        ]]);

        $container = $this->createMock(ContainerInterface::class);
        $container->method('make')->willReturnCallback(static function (string $abstract) use ($handler) {
            return match ($abstract) {
                PhpSerializerPacker::class => new PhpSerializerPacker(),
                ArraySessionHandler::class => $handler,
                default => null,
            };
        });

        $session = new Session($container, $config);
        $this->assertSame('TESTSID', $session->getName());
        return $session;
    }
}

class ArraySessionHandler implements SessionHandlerInterface
{
    public array $data = [];

    public function close(): bool
    {
        return true;
    }

    public function destroy(string $id): bool
    {
        unset($this->data[$id]);
        return true;
    }

    public function gc(int $max_lifetime): false|int
    {
        return 0;
    }

    public function open(string $path, string $name): bool
    {
        return true;
    }

    public function read(string $id): false|string
    {
        return $this->data[$id] ?? '';
    }

    public function write(string $id, string $data): bool
    {
        $this->data[$id] = $data;
        return true;
    }
}
