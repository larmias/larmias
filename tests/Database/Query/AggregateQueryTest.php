<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Query;

use Larmias\Database\Contracts\ConnectionInterface;
use LarmiasTest\Database\Builder\TestBuilder;
use PHPUnit\Framework\TestCase;

class AggregateQueryTest extends TestCase
{
    private TestBaseQuery $aggregateQuery;

    protected function setUp(): void
    {
        $this->aggregateQuery = new TestBaseQuery();
        $this->aggregateQuery->setConnection(\Mockery::mock(ConnectionInterface::class));
        $this->aggregateQuery->setBuilder(new TestBuilder());
    }
}