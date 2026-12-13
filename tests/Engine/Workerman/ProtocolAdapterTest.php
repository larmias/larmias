<?php

declare(strict_types=1);

namespace LarmiasTest\Engine\Workerman;

use Larmias\Codec\Protocol\FrameProtocol;
use Larmias\Engine\WorkerMan\Protocol\ProtocolAdapter;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class ProtocolAdapterTest extends TestCase
{
    public function testDefaultProtocol(): void
    {
        ProtocolAdapter::setProtocol(FrameProtocol::class);

        $packed = ProtocolAdapter::encode('hello');
        $this->assertSame('hello', ProtocolAdapter::decode($packed));
        $this->assertSame(strlen($packed), ProtocolAdapter::input($packed));
    }

    public function testWorkerProtocolBinding(): void
    {
        $worker = new stdClass();
        ProtocolAdapter::bindWorker($worker, new FrameProtocol());

        $connection = new stdClass();
        $connection->worker = $worker;

        $packed = ProtocolAdapter::encode('hello', $connection);
        $this->assertSame('hello', ProtocolAdapter::decode($packed, $connection));
        $this->assertSame(strlen($packed), ProtocolAdapter::input($packed, $connection));
    }
}
