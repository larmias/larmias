<?php

declare(strict_types=1);

namespace Larmias\Engine\WorkerMan\WebSocket;

use Larmias\Contracts\WebSocket\FrameInterface;

class Frame implements FrameInterface
{
    public function __construct(protected int $fd, protected mixed $data, protected int $opcode, protected bool $finish)
    {
    }

    /**
     * Workerman 的 Websocket 协议只向上层返回负载，帧头已被剥离，
     * 因此这里无法还原真实 opcode（二进制帧也会被当作文本帧），finish 统一为 true。
     *
     * @param int $fd
     * @param mixed $data
     * @return static
     */
    public static function from(int $fd, mixed $data): static
    {
        return new static($fd, $data, 0x1, true);
    }

    public function getFd(): int
    {
        return $this->fd;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    public function getOpcode(): int
    {
        return $this->opcode;
    }

    public function isFinish(): bool
    {
        return $this->finish;
    }
}