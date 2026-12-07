<?php

declare(strict_types=1);

namespace Larmias\WebSocketServer\Message;

use Larmias\Contracts\WebSocket\FrameInterface;
use Larmias\Engine\Constants\WebSocket\Opcode;

class Frame implements FrameInterface
{
    public function __construct(protected int $fd, protected mixed $data, protected int $opcode, protected bool $finish)
    {
    }

    public static function from(FrameInterface $frame, mixed $data = null): static
    {
        if ($data === null) {
            $data = $frame->getData();
        }

        return new static($frame->getFd(), $data, $frame->getOpcode(), $frame->isFinish());
    }

    public static function make(int $fd, mixed $data = null, int $opcode = Opcode::CONTINUATION, bool $finish = true): static
    {
        return new static($fd, $data, $opcode, $finish);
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