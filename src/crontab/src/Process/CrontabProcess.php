<?php

declare(strict_types=1);

namespace Larmias\Crontab\Process;

use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\Worker\OnWorkerHandleInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\Crontab\Contracts\SchedulerInterface;
use function array_merge;

class CrontabProcess implements OnWorkerHandleInterface
{
    /**
     * @var array
     */
    protected array $config = [
        'enable' => true,
        'crontab' => [],
    ];

    /**
     * @param SchedulerInterface $scheduler
     * @param ConfigInterface $config
     */
    public function __construct(
        protected SchedulerInterface $scheduler,
        ConfigInterface              $config,
    )
    {
        $this->config = array_merge($this->config, $config->get('crontab', []));
        if (!empty($this->config['crontab'])) {
            $this->scheduler->batch($this->config['crontab']);
        }
    }

    /**
     * @param WorkerInterface $worker
     * @return void
     */
    public function onWorkerHandle(WorkerInterface $worker): void
    {
        if (!$this->config['enable']) {
            return;
        }

        $this->scheduler->run();
    }
}