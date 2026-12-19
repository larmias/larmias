<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow;

use Larmias\Ai\Workflow\Contracts\WorkflowAutoResumeInterface;
use Larmias\Ai\Workflow\Contracts\WorkflowManagerInterface;
use Larmias\Contracts\ConfigInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Contracts\TimerInterface;
use NeuronAI\Workflow\Interrupt\InterruptRequest;
use NeuronAI\Workflow\Interrupt\SleepUntilRequest;
use NeuronAI\Workflow\Interrupt\WaitForEventRequest;
use NeuronAI\Workflow\WorkflowState;
use Psr\Log\LoggerInterface;
use Throwable;

use function max;
use function sprintf;
use function time;

/**
 * 进程内定时恢复：把 SleepUntil / 带 expiresAt 的等待挂到框架定时器上。
 *
 * 定时器随进程生命周期存在；进程重启或跨 worker 的恢复仍需要外部调度或运行索引。
 */
class WorkflowTimer implements WorkflowAutoResumeInterface
{
    /**
     * 定时器最小延迟：定时器早于 deadline 触发时，避免 after(0) 反复读写形成热循环.
     */
    protected const MIN_DELAY_MS = 1000;

    /**
     * 单次运行连续恢复失败的上限，超过后放弃自动恢复.
     */
    protected const MAX_ATTEMPTS = 3;

    /**
     * @var array<string, int>
     */
    protected array $timers = [];

    /**
     * @var array<string, int>
     */
    protected array $attempts = [];

    public function __construct(
        protected ContainerInterface $container,
        protected ConfigInterface $config,
    ) {
    }

    public function schedule(Workflow $workflow, WorkflowState $state): void
    {
        $runId = $workflow->getWorkflowId();

        if ($runId === null) {
            return;
        }

        $this->cancelRun($runId);

        if (! $this->enabled() || ! $state->isInterrupted()) {
            return;
        }

        $dueAt = $this->dueAt($state->getInterruptRequest());

        if ($dueAt === null) {
            return;
        }

        $timer = $this->timer();
        $name = $workflow->getDefinitionName();

        if ($timer === null || $name === null) {
            return;
        }

        $delay = max(self::MIN_DELAY_MS, (int) (max(0, $dueAt - time()) * 1000));

        try {
            $this->timers[$runId] = $timer->after($delay, function () use ($name, $runId): void {
                unset($this->timers[$runId]);

                $this->resume($name, $runId);
            });
        } catch (Throwable) {
            // 定时器不可用时保留手动 resume 路径。
        }
    }

    public function cancel(Workflow $workflow): void
    {
        $runId = $workflow->getWorkflowId();

        if ($runId !== null) {
            $this->cancelRun($runId);
        }
    }

    protected function dueAt(?InterruptRequest $request): ?int
    {
        if ($request instanceof SleepUntilRequest) {
            return $request->getWakeAt()->getTimestamp();
        }

        if ($request instanceof WaitForEventRequest) {
            return $request->getExpiresAt()?->getTimestamp();
        }

        return null;
    }

    protected function resume(string $name, string $runId): void
    {
        $coroutine = $this->coroutine();

        if ($coroutine !== null) {
            try {
                $coroutine->create(fn () => $this->resumeNow($name, $runId));

                return;
            } catch (Throwable) {
            }
        }

        $this->resumeNow($name, $runId);
    }

    protected function resumeNow(string $name, string $runId): void
    {
        try {
            $manager = $this->container->get(WorkflowManagerInterface::class);

            if (! $manager instanceof WorkflowManagerInterface) {
                return;
            }

            $manager->resume($name, null, $runId);
            unset($this->attempts[$runId]);
        } catch (Throwable $e) {
            // 运行已不存在或已被其他 worker 推进时无需重试；其余失败必须重新排程，
            // 否则运行开头的 cancel() 已经摘掉定时器，一次失败就永久失去自动恢复
            $this->logger()?->warning(
                sprintf('Workflow [%s] run [%s] auto resume failed: %s', $name, $runId, $e->getMessage()),
                ['exception' => $e]
            );

            $this->reschedule($name, $runId);
        }
    }

    /**
     * 恢复失败且运行仍停在到期中断上时，按次数退避重新排程.
     */
    protected function reschedule(string $name, string $runId): void
    {
        $attempt = ($this->attempts[$runId] ?? 0) + 1;

        if ($attempt > self::MAX_ATTEMPTS) {
            unset($this->attempts[$runId]);
            $this->logger()?->error(sprintf(
                'Workflow [%s] run [%s] auto resume abandoned after %d attempts.',
                $name,
                $runId,
                self::MAX_ATTEMPTS
            ));

            return;
        }

        try {
            $manager = $this->container->get(WorkflowManagerInterface::class);

            if (! $manager instanceof WorkflowManagerInterface) {
                return;
            }

            $snapshot = $manager->status($name, $runId);

            if ($snapshot === null || $snapshot->interrupt === null || $this->dueAt($snapshot->interrupt) === null) {
                return;
            }

            $timer = $this->timer();

            if ($timer === null) {
                return;
            }

            $this->attempts[$runId] = $attempt;
            $this->timers[$runId] = $timer->after(self::MIN_DELAY_MS * $attempt, function () use ($name, $runId): void {
                unset($this->timers[$runId]);

                $this->resume($name, $runId);
            });
        } catch (Throwable $e) {
            $this->logger()?->warning(
                sprintf('Workflow [%s] run [%s] auto reschedule failed: %s', $name, $runId, $e->getMessage()),
                ['exception' => $e]
            );
        }
    }

    protected function cancelRun(string $runId): void
    {
        unset($this->attempts[$runId]);

        if (! isset($this->timers[$runId])) {
            return;
        }

        try {
            $this->timer()?->del($this->timers[$runId]);
        } catch (Throwable) {
        }

        unset($this->timers[$runId]);
    }

    protected function enabled(): bool
    {
        return (bool) $this->config->get('ai.workflow.timer.auto_resume', true);
    }

    protected function timer(): ?TimerInterface
    {
        if (! $this->available(TimerInterface::class)) {
            return null;
        }

        $timer = $this->container->get(TimerInterface::class);

        return $timer instanceof TimerInterface ? $timer : null;
    }

    protected function coroutine(): ?CoroutineInterface
    {
        if (! $this->available(CoroutineInterface::class)) {
            return null;
        }

        $coroutine = $this->container->get(CoroutineInterface::class);

        return $coroutine instanceof CoroutineInterface ? $coroutine : null;
    }

    protected function available(string $abstract): bool
    {
        return $this->container->has($abstract) || $this->container->exists($abstract);
    }

    protected function logger(): ?LoggerInterface
    {
        if (! $this->available(LoggerInterface::class)) {
            return null;
        }

        $logger = $this->container->get(LoggerInterface::class);

        return $logger instanceof LoggerInterface ? $logger : null;
    }
}
