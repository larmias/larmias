<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Commands;

use Larmias\AsyncQueue\Contracts\QueueDriverInterface;
use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\Framework\Commands\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;
use Throwable;

class ReloadFailedMessageCommand extends Command
{
    /**
     * @var string
     */
    protected string $name = 'queue:reload';

    /**
     * @var string
     */
    protected string $description = 'Reload all failed message into waiting queue.';

    /**
     * @throws Throwable
     */
    public function handle(): void
    {
        $name = $this->input->getArgument('name');
        $queue = $this->input->getOption('queue');
        /** @var QueueDriverInterface $driver */
        $driver = $this->container->get(QueueInterface::class)->driver($name);
        $num = $driver->reloadFailMessage($queue);
        $this->output->writeln(sprintf('<fg=green>Reload %d failed message into waiting queue.</>', $num));
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'The name of queue.');
        $this->addOption('queue', 'q', InputOption::VALUE_OPTIONAL, 'The channel name of queue.');
    }
}