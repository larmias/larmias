<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Job;
use Larmias\AsyncQueue\Message\Message;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class JobTest extends TestCase
{
    public function testGetters(): void
    {
        $message = new Message('Handler', ['id' => 1], 'abc', 2, 5, 'emails');
        $job = new Job($message, $this->createMock(QueueDriverInterface::class));

        $this->assertSame(['id' => 1], $job->getData());
        $this->assertSame(2, $job->getAttempts());
        $this->assertSame(5, $job->getMaxAttempts());
        $this->assertSame($message, $job->getMessage());
    }

    public function testAckDelegatesToDriver(): void
    {
        $message = new Message('Handler');
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('ack')->with($message)->willReturn(true);

        $this->assertTrue((new Job($message, $driver))->ack());
    }

    public function testFailDelegatesToDriver(): void
    {
        $message = new Message('Handler');
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('fail')->with($message)->willReturn(true);

        $this->assertTrue((new Job($message, $driver))->fail());
    }

    public function testDeleteDelegatesToDriver(): void
    {
        $message = new Message('Handler');
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('delete')->with($message)->willReturn(true);

        $this->assertTrue((new Job($message, $driver))->delete());
    }

    public function testReloadDelegatesToDriver(): void
    {
        $message = new Message('Handler');
        $reloaded = new Message('Handler');
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->expects($this->once())->method('retry')->with($message, 10)->willReturn($reloaded);

        $this->assertSame($reloaded, (new Job($message, $driver))->reload(10));
    }

    public function testReloadCanReturnNull(): void
    {
        $message = new Message('Handler');
        $driver = $this->createMock(QueueDriverInterface::class);
        $driver->method('retry')->willReturn(null);

        $this->assertNull((new Job($message, $driver))->reload());
    }
}
