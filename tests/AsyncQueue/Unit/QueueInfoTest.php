<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Unit;

use Larmias\AsyncQueue\Message\QueueInfo;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class QueueInfoTest extends TestCase
{
    public function testFromArray(): void
    {
        $info = QueueInfo::fromArray([
            'waiting' => 1,
            'delayed' => 2,
            'failed' => 3,
            'timeout' => 4,
        ]);

        $this->assertSame(1, $info->getWaiting());
        $this->assertSame(2, $info->getDelayed());
        $this->assertSame(3, $info->getFailed());
        $this->assertSame(4, $info->getTimeout());
        $this->assertSame([
            'waiting' => 1,
            'delayed' => 2,
            'failed' => 3,
            'timeout' => 4,
            'processing' => 0,
        ], $info->toArray());
    }

    public function testFormArrayAlias(): void
    {
        $info = QueueInfo::formArray(['waiting' => 8]);

        $this->assertSame(8, $info->getWaiting());
        $this->assertSame(0, $info->getDelayed());
    }

    public function testFromArrayIgnoresUnknownKeys(): void
    {
        $info = QueueInfo::fromArray(['waiting' => '3', 'unknown' => 9]);

        $this->assertSame(3, $info->getWaiting());
        $this->assertSame([
            'waiting' => 3,
            'delayed' => 0,
            'failed' => 0,
            'timeout' => 0,
            'processing' => 0,
        ], $info->toArray());
    }

    public function testSetters(): void
    {
        $info = new QueueInfo();
        $info->setWaiting(1);
        $info->setDelayed(2);
        $info->setFailed(3);
        $info->setTimeout(4);

        $this->assertSame(['waiting' => 1, 'delayed' => 2, 'failed' => 3, 'timeout' => 4, 'processing' => 0], $info->toArray());
    }
}
