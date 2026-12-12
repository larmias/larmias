<?php

declare(strict_types=1);

namespace LarmiasTest\Snowflake;

use Larmias\Contracts\ContainerInterface;
use Larmias\Snowflake\Contracts\SequenceResolverInterface;
use Larmias\Snowflake\IdGenerator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class IdGeneratorTest extends TestCase
{
    public function testWorkerBitsFollowSetter(): void
    {
        $container = $this->createStub(ContainerInterface::class);
        $container->method('make')->willReturn($this->createStub(SequenceResolverInterface::class));
        $generator = new IdGenerator($container);
        $generator->setDatacenterId(2);
        foreach ([3, 7] as $worker) {
            $generator->setWorkerId($worker);
            $parts = $generator->parseId($generator->id(), true);
            self::assertSame($worker, $parts['workerid']);
            self::assertSame(2, $parts['datacenter']);
        }
    }
}
