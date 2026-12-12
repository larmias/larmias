<?php

declare(strict_types=1);

namespace LarmiasTest\Support;

use Larmias\Support\System;
use PHPUnit\Framework\Attributes\Group;

use function Larmias\Support\get_cpu_num;
use function Larmias\Support\is_unix;

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class SystemTest extends TestCase
{
    public function testEnvironmentFlags(): void
    {
        $this->assertTrue(System::isCli());
        $this->assertIsBool(System::isUnix());
        $this->assertIsBool(System::isWindows());
        $this->assertIsBool(System::isMac());
        $this->assertSame(System::isUnix(), is_unix());
    }

    public function testGetCpuCoresNum(): void
    {
        $cores = System::getCpuCoresNum();

        $this->assertIsInt($cores);
        $this->assertGreaterThanOrEqual(1, $cores);
        $this->assertSame($cores, get_cpu_num());
    }

    public function testSetProcessTitle(): void
    {
        $this->assertIsBool(System::setProcessTitle('larmias-support-test'));
    }
}
