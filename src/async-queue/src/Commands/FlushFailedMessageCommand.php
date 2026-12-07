<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Commands;

use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\Framework\Commands\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class FlushFailedMessageCommand extends Command
{
    /**
     * @var string
     */
    protected string $name = 'queue:flush';

    /**
     * @var string
     */
    protected string $description = 'Flush all of the failed queue jobs.';

    /**
     * @throws Throwable
     */
    public function handle(): void
    {
        $name = $this->input->getArgument('name');
        $queue = $this->input->getOption('queue');
        /** @var QueueDriverInterface $driver */
        $driver = $this->container->get(QueueInterface::class)->driver($name);
        $driver->flush($queue);
        $this->output->writeln('<fg=red>Flush all message from failed queue.</>');
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'The name of queue.');
        $this->addOption('queue', 'q', InputOption::VALUE_OPTIONAL, 'The channel name of queue.');
    }
}