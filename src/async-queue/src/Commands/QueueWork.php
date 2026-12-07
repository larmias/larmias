<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Commands;

use Larmias\AsyncQueue\Worker;
use Larmias\Framework\Commands\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class QueueWork extends Command
{
    /**
     * @var string
     */
    protected string $name = 'queue:work';

    /**
     * @var string
     */
    protected string $description = 'Process the next job on a queue.';

    /**
     * @throws Throwable
     */
    public function handle(): void
    {
        $name = $this->input->getArgument('name');
        $queue = $this->input->getOption('queue');
        /** @var Worker $worker */
        $worker = $this->container->get(Worker::class);
        $worker->run($name, $queue);
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'The name of queue.')
            ->addOption('queue', 'q', InputOption::VALUE_OPTIONAL, 'The channel name of queue.');
    }
}