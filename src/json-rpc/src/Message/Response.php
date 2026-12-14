<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Message;

use Larmias\JsonRpc\Contracts\ErrorInterface;
use Larmias\JsonRpc\Contracts\ResponseInterface;

class Response implements ResponseInterface
{
    public function __construct(
        protected mixed $result = null,
        protected ?ErrorInterface $error = null,
        protected string $jsonrpc = '2.0',
        protected int|string|null $id = null,
    ) {
    }

    public function getResult(): mixed
    {
        return $this->result;
    }

    public function setResult(mixed $result): void
    {
        $this->result = $result;
    }

    public function getError(): ?ErrorInterface
    {
        return $this->error;
    }

    public function setError(?ErrorInterface $error): void
    {
        $this->error = $error;
    }

    public function getJsonrpc(): string
    {
        return $this->jsonrpc;
    }

    public function setJsonrpc(string $jsonrpc): void
    {
        $this->jsonrpc = $jsonrpc;
    }

    public function getId(): int|string|null
    {
        return $this->id;
    }

    public function setId(int|string|null $id): void
    {
        $this->id = $id;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'jsonrpc' => $this->jsonrpc,
            'id' => $this->id,
        ];
        if ($this->error !== null) {
            $data['error'] = $this->error;
        } else {
            $data['result'] = $this->result;
        }

        return $data;
    }
}
