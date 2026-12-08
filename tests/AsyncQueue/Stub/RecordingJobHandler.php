<?php

declare(strict_types=1);

namespace LarmiasTest\AsyncQueue\Stub;

use Larmias\AsyncQueue\Contracts\JobHandlerInterface;
use Larmias\AsyncQueue\Contracts\JobInterface;

class RecordingJobHandler implements JobHandlerInterface
{
    /**
     * @var array<int, array>
     */
    public static array $handled = [];

    public function handle(JobInterface $job): void
    {
        self::$handled[] = $job->getData();
        $job->ack();
    }

    public static function reset(): void
    {
        self::$handled = [];
    }
}
