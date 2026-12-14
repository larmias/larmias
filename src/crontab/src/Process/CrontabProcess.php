<?php

declare(strict_types=1);

namespace Larmias\Crontab\Process;

use InvalidArgumentException;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\LoggerInterface;
use Larmias\Contracts\Worker\OnWorkerHandleInterface;
use Larmias\Contracts\Worker\WorkerInterface;
use Larmias\Crontab\Contracts\ParserInterface;
use Larmias\Crontab\Contracts\SchedulerInterface;
use Larmias\Crontab\Crontab;
use Throwable;
use UnexpectedValueException;

use function array_merge;
use function get_debug_type;
use function is_array;
use function Larmias\Support\format_exception;
use function sprintf;

class CrontabProcess implements OnWorkerHandleInterface
{
    /**
     * @var array<string, mixed>
     */
    protected array $config = [
        'enable' => true,
        'crontab' => [],
    ];

    public function __construct(
        protected SchedulerInterface $scheduler,
        protected ParserInterface $parser,
        ConfigInterface $config,
        protected ?LoggerInterface $logger = null,
    ) {
        $config = $config->get('crontab', []);
        if (! is_array($config)) {
            throw new UnexpectedValueException('crontab config must be an array');
        }

        $this->config = array_merge($this->config, $config);
        if (! is_array($this->config['crontab'])) {
            throw new UnexpectedValueException('crontab list must be an array');
        }

        foreach ($this->config['crontab'] as $crontab) {
            if (! $crontab instanceof Crontab) {
                throw new UnexpectedValueException(sprintf('Invalid crontab task, expected %s, %s given', Crontab::class, get_debug_type($crontab)));
            }

            if (! $this->parser->isValid($crontab->getRule())) {
                throw new InvalidArgumentException(sprintf('Invalid crontab rule [%s]: %s', $crontab->getName(), $crontab->getRule()));
            }

            $this->scheduler->add($crontab);
        }
    }

    public function onWorkerHandle(WorkerInterface $worker): void
    {
        if (! $this->config['enable']) {
            return;
        }

        try {
            $this->scheduler->run();
        } catch (Throwable $e) {
            $this->logger?->error(format_exception($e));
        }
    }
}
