<?php

declare(strict_types=1);

namespace Larmias\Crontab;

use InvalidArgumentException;
use Larmias\Contracts\LoggerInterface;
use Larmias\Crontab\Contracts\ExecutorInterface;
use Larmias\Crontab\Contracts\ParserInterface;
use Larmias\Crontab\Contracts\SchedulerInterface;
use SplQueue;
use Throwable;

use function array_intersect_key;
use function get_debug_type;
use function Larmias\Support\format_exception;
use function sprintf;
use function time;

class Scheduler implements SchedulerInterface
{
    /**
     * @var Crontab[]
     */
    protected array $list = [];

    /**
     * 每个任务最近一次已入队的执行时间戳.
     * @var array<string, int>
     */
    protected array $lastScheduled = [];

    /**
     * 最近一次执行调度的秒级时间戳，避免高频 handle 空转.
     */
    protected int $lastRunSecond = 0;

    /**
     * 解析失败的任务规则，规则变化前不再重复解析和记录日志.
     * @var array<string, string>
     */
    protected array $failedRules = [];

    public function __construct(
        protected ParserInterface $parser,
        protected ExecutorInterface $executor,
        protected ?LoggerInterface $logger = null
    ) {
    }

    public function add(Crontab $crontab): self
    {
        if ($crontab->getName() === '' || $crontab->getRule() === '' || $crontab->getHandler() === null) {
            $this->logger?->warning(sprintf('Crontab task [%s] ignored: name, rule and handler are required', $crontab->getName()));
            return $this;
        }

        if (! $this->parser->isValid($crontab->getRule())) {
            $this->logger?->error(sprintf('Crontab task [%s] ignored: invalid rule %s', $crontab->getName(), $crontab->getRule()));
            return $this;
        }

        $this->list[$crontab->getName()] = $crontab;
        return $this;
    }

    /**
     * @param Crontab[] $list
     */
    public function batch(array $list): self
    {
        foreach ($list as $crontab) {
            if (! $crontab instanceof Crontab) {
                throw new InvalidArgumentException(sprintf('Crontab batch item must be an instance of %s, %s given', Crontab::class, get_debug_type($crontab)));
            }

            $this->add($crontab);
        }

        return $this;
    }

    public function run(): void
    {
        $now = time();
        if ($now === $this->lastRunSecond) {
            return;
        }
        $this->lastRunSecond = $now;

        $queue = $this->schedule();
        while (! $queue->isEmpty()) {
            $crontab = $queue->dequeue();
            try {
                $this->executor->execute($crontab);
            } catch (Throwable $e) {
                $this->logger?->error(sprintf('Crontab task [%s] execute failed: %s', $crontab->getName(), format_exception($e)));
            }
        }
    }

    /**
     * @return SplQueue<Crontab>
     */
    public function schedule(): SplQueue
    {
        $queue = new SplQueue();
        $now = time();
        foreach ($this->list as $name => $crontab) {
            if (! $crontab->isEnable()) {
                continue;
            }

            $rule = $crontab->getRule();
            if (($this->failedRules[$name] ?? null) === $rule) {
                continue;
            }

            try {
                $times = $this->parser->parse($rule, $now);
                unset($this->failedRules[$name]);
            } catch (Throwable $e) {
                $this->failedRules[$name] = $rule;
                $this->logger?->error(sprintf('Crontab task [%s] parse failed: %s', $name, format_exception($e)));
                continue;
            }

            $last = $this->lastScheduled[$name] ?? 0;
            $caughtUp = false;
            foreach ($times as $time) {
                if ($time <= $last) {
                    continue;
                }

                $last = $time;
                if ($time <= $now) {
                    // 过期 occurrence 每个 tick 只补跑一次，避免进程暂停后集中回补
                    if ($caughtUp) {
                        continue;
                    }
                    $caughtUp = true;
                    $queue->enqueue((clone $crontab)->setExecuteTime($now));
                    continue;
                }

                $queue->enqueue((clone $crontab)->setExecuteTime($time));
            }

            $this->lastScheduled[$name] = $last;
        }

        $this->lastScheduled = array_intersect_key($this->lastScheduled, $this->list);
        $this->failedRules = array_intersect_key($this->failedRules, $this->list);

        return $queue;
    }
}
