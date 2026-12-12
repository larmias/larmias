<?php

declare(strict_types=1);

namespace Larmias\Ai\Workflow\Nodes\Concerns;

use DateTimeImmutable;
use NeuronAI\Agent\Interrupt\Action;
use NeuronAI\Agent\Interrupt\ApprovalRequest;

use function max;

/**
 * 在节点内声明人工卡点、外部事件等待与定时暂停。
 *
 * 用法：
 *
 *   final class ReviewNode extends Node
 *   {
 *       use Interrupts;
 *
 *       public function __invoke(StartEvent $event, WorkflowState $state): StopEvent
 *       {
 *           $payload = $this->approve('确认继续？', [new Action('review', '审核')]);
 *
 *           if ($payload === null) {
 *               // 审批超时：按拒绝处理
 *               return new StopEvent(['approved' => false]);
 *           }
 *
 *           $state->set('decision', $payload['review'] ?? null);
 *
 *           return new StopEvent();
 *       }
 *   }
 */
trait Interrupts
{
    /**
     * 暂停等待指定名称的外部事件；超时返回 null.
     * @return null|array<string, mixed>
     */
    protected function waitFor(string $event, ?DateTimeImmutable $expiresAt = null): ?array
    {
        return $this->awaitEvent($event, $expiresAt);
    }

    /**
     * 暂停等待人工审批；超时返回 null，节点必须据此拒绝，不能当成「通过但载荷为空」继续执行.
     *
     * @param array<Action> $actions
     * @return null|array<string, mixed>
     */
    protected function approve(string $message, array $actions = [], ?DateTimeImmutable $expiresAt = null): ?array
    {
        $payload = $this->interrupt(new ApprovalRequest($message, $actions, $expiresAt));
        $timedOut = $this->timedOut;
        $this->timedOut = false;

        if ($timedOut) {
            return null;
        }

        return $payload ?? [];
    }

    /**
     * 暂停到指定时间.
     */
    protected function delayUntil(DateTimeImmutable $wakeAt): void
    {
        $this->sleepUntil($wakeAt);
    }

    /**
     * 暂停指定秒数，0 表示当前时刻.
     */
    protected function delay(int $seconds): void
    {
        $this->delayUntil((new DateTimeImmutable())->modify('+' . max(0, $seconds) . ' seconds'));
    }
}
