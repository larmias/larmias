<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Agent\Tools\Tool;

class ApprovalTool extends Tool
{
    protected string $name = 'danger_action';

    protected ?string $description = 'Perform a sensitive action that needs human approval.';

    public function __construct(protected SampleService $service)
    {
    }

    public function __invoke(): string
    {
        return 'executed:' . $this->service->value();
    }

    protected function properties(): array
    {
        return [];
    }

    /**
     * 返回字符串表示需要审批，同时作为审批理由.
     */
    protected function approvalPolicy(): bool|string
    {
        return '该操作会影响线上数据，需要人工确认';
    }
}
