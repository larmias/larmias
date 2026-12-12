<?php

declare(strict_types=1);

namespace LarmiasTest\Lock;

use Larmias\Lock\LockUtils;
use PHPUnit\Framework\Attributes\Group;
use Throwable;

/**
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class LockerTest extends TestCase
{
    /**
     * @throws Throwable
     */
    public function testAcquire(): void
    {
        LockUtils::acquire(__FUNCTION__, function () {
            sleep(2);
        });
        $this->assertTrue(true);
    }
}
