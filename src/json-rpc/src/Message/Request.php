<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Message;

use Larmias\JsonRpc\Contracts\RequestInterface;

class Request implements RequestInterface
{
    /**
     * @var bool 报文中是否显式携带 id（区分 notification）
     */
    protected bool $hasId = true;

    /**
     * @param array<array-key, mixed> $params
     */
    public function __construct(
        protected string $method,
        protected array $params = [],
        protected string $jsonrpc = '2.0',
        protected int|string|null $id = null,
    ) {
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function setMethod(string $method): void
    {
        $this->method = $method;
    }

    /**
     * @return array<array-key, mixed>
     */
    public function getParams(): array
    {
        return $this->params;
    }

    /**
     * @param array<array-key, mixed> $params
     */
    public function setParams(array $params): void
    {
        $this->params = $params;
    }

    public function getJsonRpc(): string
    {
        return $this->jsonrpc;
    }

    public function setJsonRpc(string $jsonrpc): void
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

    public function setHasId(bool $hasId): void
    {
        $this->hasId = $hasId;
    }

    public function isNotification(): bool
    {
        return ! $this->hasId;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $data = [
            'method' => $this->method,
            'params' => $this->params,
            'jsonrpc' => $this->jsonrpc,
        ];
        if (! $this->isNotification()) {
            $data['id'] = $this->id;
        }

        return $data;
    }
}
