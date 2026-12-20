<?php

declare(strict_types=1);

namespace LarmiasTest\Ai\Assistant\Tests\Support;

use Larmias\HttpServer\Handler\SseHandler;
use Stringable;

/**
 * 记录 SSE 帧的处理器，用于离线验证输出流，不依赖 HTTP 服务。
 */
final class RecordingSse extends SseHandler
{
    /**
     * @var array<int, array<string, mixed>>
     */
    public array $frames = [];

    public bool $ended = false;

    public function __construct()
    {
    }

    public function send(array|string|Stringable $data): bool
    {
        if (is_array($data)) {
            $this->frames[] = $data;
        }

        return true;
    }

    public function end(string|Stringable $data = ''): void
    {
        $this->ended = true;
    }

    /**
     * 取出某类事件的载荷.
     * @return array<int, array<string, mixed>>
     */
    public function payloads(string $event): array
    {
        $result = [];

        foreach ($this->frames as $frame) {
            if (($frame['event'] ?? '') === $event) {
                $result[] = (array) json_decode((string) ($frame['data'] ?? '{}'), true);
            }
        }

        return $result;
    }
}
