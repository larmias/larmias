<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Larmias\Contracts\CollectionInterface;
use Larmias\Database\Query\BaseQuery;
use function Larmias\Collection\collect;

class TestBaseQuery extends BaseQuery
{
    public function get(): CollectionInterface
    {
        return collect();
    }

    public function first(): array
    {
        return [];
    }

    public function value(string $name, mixed $default = null): mixed
    {
        return $default;
    }
}