<?php

declare(strict_types=1);

namespace LarmiasTest\Session;

use Larmias\Di\Container;
use Larmias\Session\Handler\RedisHandler;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class RedisHandlerTest extends TestCase
{
    private RedisHandler $handler;

    protected function setUp(): void
    {
        $this->handler = new RedisHandler(Container::getInstance(), [
            'prefix' => 'test_session:',
            'expire' => 3600,
        ]);
    }

    public function testWrite(): void
    {
        $sessionId = 'test_session_id';
        $sessionData = 'test_session_data';
        $result = $this->handler->write($sessionId, $sessionData);
        $this->assertTrue($result);
    }

    public function testRead(): void
    {
        $sessionId = 'test_session_id';
        $sessionData = 'test_session_data';
        $result = $this->handler->read($sessionId);
        $this->assertEquals($sessionData, $result);
    }

    public function testReadNonExistent(): void
    {
        $sessionId = 'non_existent_session_id';
        $result = $this->handler->read($sessionId);
        $this->assertEquals('', $result);
    }

    public function testDestroy(): void
    {
        $sessionId = 'test_session_id';
        $result = $this->handler->destroy($sessionId);
        $this->assertTrue($result);
    }

    public function testDestroyNonExistent(): void
    {
        $sessionId = 'non_existent_session_id';
        $result = $this->handler->destroy($sessionId);
        $this->assertFalse($result);
    }
}
