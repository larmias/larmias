<?php

declare(strict_types=1);

namespace LarmiasTest\Coroutine;

use Larmias\Contracts\Sync\LockerInterface;
use LarmiasTest\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->requireEngineProcess();
    }

    public function newLocker(): LockerInterface
    {
        return $this->container()->get(LockerInterface::class);
    }
}
