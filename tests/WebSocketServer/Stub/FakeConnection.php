<?php

declare(strict_types=1);

namespace LarmiasTest\WebSocketServer\Stub;

use Larmias\Contracts\WebSocket\ConnectionInterface;

class FakeConnection implements ConnectionInterface
{
    /** @var array<int, string> */
    public array $sent = [];

    public bool $closed = false;

    public int $closeCount = 0;

    public function __construct(protected int $id, protected FakeRequest $request)
    {
    }

    public function send(mixed $data): mixed
    {
        $this->sent[] = (string) $data;
        return true;
    }

    public function recv(): mixed
    {
        return null;
    }

    public function close(): bool
    {
        ++$this->closeCount;
        $this->closed = true;
        return true;
    }

    public function getRawConnection(): mixed
    {
        return null;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getFd(): int
    {
        return $this->id;
    }

    public function getRequest(): FakeRequest
    {
        return $this->request;
    }
}
