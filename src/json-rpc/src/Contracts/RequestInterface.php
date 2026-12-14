<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Contracts;

use JsonSerializable;

interface RequestInterface extends JsonSerializable
{
    public function getMethod(): string;

    public function setMethod(string $method): void;

    /**
     * @return array<array-key, mixed>
     */
    public function getParams(): array;

    /**
     * @param array<array-key, mixed> $params
     */
    public function setParams(array $params): void;

    public function getJsonRpc(): string;

    public function setJsonRpc(string $jsonrpc): void;

    public function getId(): int|string|null;

    public function setId(int|string|null $id): void;

    /**
     * 报文是否携带 id。未携带 id 的请求为 notification，服务端不应回包。
     */
    public function isNotification(): bool;
}
