<?php

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;

class ExampleJobHandler implements JobHandlerInterface
{
    public function handle(JobInterface $job): void
    {
        var_dump($job->getMessage()->getMessageId() . '执行了...');
        $job->ack();
    }
}