<?php

declare(strict_types=1);

namespace Larmias\Framework\Commands;

use Closure;
use Larmias\Command\Command as BaseCommand;
use Larmias\Contracts\ApplicationInterface;
use Larmias\Engine\Contracts\KernelInterface;
use Larmias\Engine\Contracts\WorkerInterface;
use Larmias\Framework\Support\ApplicationInitializer;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function Larmias\Framework\run;

abstract class Command extends BaseCommand
{
    protected KernelInterface $kernel;

    protected WorkerInterface $worker;

    protected bool $inEngineContainer = true;

    public function __construct(protected ApplicationInterface $app)
    {
        parent::__construct();
    }

    /**
     * @throws Throwable
     */
    public function execute(InputInterface $input, OutputInterface $output): int
    {
        if (! $this->inEngineContainer) {
            ApplicationInitializer::ensure($this->app);

            return parent::execute($input, $output);
        }
        run(function ($worker, $kernel) use ($input, $output) {
            $this->worker = $worker;
            $this->kernel = $kernel;
            parent::execute($input, $output);
        }, [
            'worker_exit_condition' => $this->workerExitCondition(),
        ]);
        return self::SUCCESS;
    }

    public function workerExitCondition(): ?Closure
    {
        return null;
    }
}
