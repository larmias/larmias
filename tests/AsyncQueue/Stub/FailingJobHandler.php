<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;
use RuntimeException;

class FailingJobHandler implements JobHandlerInterface
{
    public function handle(JobInterface $job): void
    {
        throw new RuntimeException('job failed');
    }
}
