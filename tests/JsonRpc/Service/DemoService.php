<?php

declare(strict_types=1);

namespace LarmiasTest\JsonRpc\Service;

use RuntimeException;

class DemoService
{
    /**
     * @return array{id: int, name: string}
     */
    public function foo(int $id): array
    {
        return ['id' => $id, 'name' => 'foo'];
    }

    public function bar(string $name): string
    {
        return 'bar:' . $name;
    }

    public function fail(): void
    {
        throw new RuntimeException('boom', 1234);
    }
}
