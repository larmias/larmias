<?php

declare(strict_types=1);

namespace Larmias\Crontab\Executor;

use Larmias\Crontab\Crontab;
use Larmias\Crontab\Executor;

class WorkerExecutor extends Executor
{
    public function execute(Crontab $crontab): void
    {
        $this->handle($crontab);
    }
}
