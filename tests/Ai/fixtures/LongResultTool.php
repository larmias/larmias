<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Larmias\Ai\Agent\Tools\Tool;

/**
 * 返回超长文本的工具，用于验证结果截断.
 */
final class LongResultTool extends Tool
{
    public const RESULT = 'abcdefghijklmnopqrstuvwxyz0123456789';

    protected string $name = 'long_result';

    protected ?string $description = 'Return a long result.';

    public function __invoke(): string
    {
        return self::RESULT;
    }

    protected function properties(): array
    {
        return [];
    }
}
