<?php

declare(strict_types=1);

namespace Larmias\JsonRpc\Contracts;

use JsonSerializable;

interface ResponseInterface extends JsonSerializable
{
    public function getResult(): mixed;

    public function setResult(mixed $result): void;

    public function getError(): ?ErrorInterface;

    public function setError(?ErrorInterface $error): void;

    public function getJsonrpc(): string;

    public function setJsonrpc(string $jsonrpc): void;

    public function getId(): int|string|null;

    public function setId(int|string|null $id): void;
}
