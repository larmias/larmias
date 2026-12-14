<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Message;

use Larmias\JsonRpc\Contracts\ErrorInterface;

class Error implements ErrorInterface
{
    public function __construct(protected int $code, protected string $message = '', protected mixed $data = null)
    {
    }

    public function getCode(): int
    {
        return $this->code;
    }

    public function setCode(int $code): void
    {
        $this->code = $code;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function setMessage(string $message): void
    {
        $this->message = $message;
    }

    public function getData(): mixed
    {
        return $this->data;
    }

    public function setData(mixed $data): void
    {
        $this->data = $data;
    }

    /**
     * @return array{code: int, message: string, data: mixed}
     */
    public function jsonSerialize(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'data' => $this->data,
        ];
    }
}
