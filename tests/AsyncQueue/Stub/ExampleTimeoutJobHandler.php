<?php

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;

class ExampleTimeoutJobHandler implements JobHandlerInterface
{
    public function handle(JobInterface $job): void
    {
        var_dump($job->getMessage()->getMessageId() . '执行了...');
        $count = 0;
        while (true) {
            if ($count > 5) {
                break;
            }
            sleep(1);
            $count++;
        }
        $job->ack();
        var_dump($job->getMessage()->getMessageId() . '执行结束...');
    }
}