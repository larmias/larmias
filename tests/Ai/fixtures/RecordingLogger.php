<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Fixtures;

use Psr\Log\AbstractLogger;
use Stringable;

/**
 * 记录日志条目的测试替身.
 */
final class RecordingLogger extends AbstractLogger
{
    /**
     * @var array<int, array{level: mixed, message: string, context: array<string, mixed>}>
     */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
