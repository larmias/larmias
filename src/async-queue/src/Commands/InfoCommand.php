<?php

declare(strict_types=1);

namespace Larmias\AsyncQueue\Commands;

use Larmias\AsyncQueue\Contracts\QueueInterface;
use Larmias\Framework\Commands\Command;
use Symfony\Component\Console\Input\InputArgument;
use Throwable;

class InfoCommand extends Command
{
    /**
     * @var string
     */
    protected string $name = 'queue:info';

    /**
     * @var string
     */
    protected string $description = 'Get all messages from the queue.';

    /**
     * @throws Throwable
     */
    public function handle(): void
    {
        $name = $this->input->getArgument('name');
        /** @var QueueInterface $queue */
        $queue = $this->container->get(QueueInterface::class);
        $status = $queue->driver($name)->info()->toArray();
        foreach ($status as $key => $count) {
            $this->output->writeln(sprintf('<fg=green>%s count is %d.</>', $key, $count));
        }
    }

    protected function configure(): void
    {
        $this->addArgument('name', InputArgument::OPTIONAL, 'The name of queue.');
    }
}