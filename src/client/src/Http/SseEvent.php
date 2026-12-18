<?php

declare(strict_types=1);

namespace Larmias\Client\Http;

class SseEvent
{
    protected string $id = '';

    protected string $event = 'message';

    protected string $data = '';

    protected int $retry = 0;

    public function getId(): string
    {
        return $this->id;
    }

    public function setId(string $id): self
    {
        $this->id = $id;
        return $this;
    }

    public function getEvent(): string
    {
        return $this->event;
    }

    public function setEvent(string $event): self
    {
        $this->event = $event;
        return $this;
    }

    public function getData(): string
    {
        return $this->data;
    }

    public function setData(string $data): self
    {
        $this->data = $data;
        return $this;
    }

    public function getRetry(): int
    {
        return $this->retry;
    }

    public function setRetry(int $retry): self
    {
        $this->retry = $retry;
        return $this;
    }

    /**
     * @return array{id: string, event: string, data: string, retry: int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'event' => $this->event,
            'data' => $this->data,
            'retry' => $this->retry,
        ];
    }
}
