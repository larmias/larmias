<?php

declare(strict_types=1);

namespace Larmias\Crontab\Contracts;

use Larmias\Crontab\Crontab;
use SplQueue;

interface SchedulerInterface
{
    public function add(Crontab $crontab): SchedulerInterface;

    /**
     * @param Crontab[] $list
     */
    public function batch(array $list): SchedulerInterface;

    public function run(): void;

    /**
     * @return SplQueue<Crontab>
     */
    public function schedule(): SplQueue;
}
