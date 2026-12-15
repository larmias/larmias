<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Generator;
use Larmias\Contracts\ContextInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Pool\DbProxy;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

class CursorTestProxy extends DbProxy
{
    public function __construct(ContextInterface $context, private Connection $connection)
    {
        $this->context = $context;
        $this->config = ['name' => 'test'];
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }
}

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class CursorLifecycleTest extends TestCase
{
    public function testIndependentCursorReleasesOwnConnectionOnceEvenAfterTransactionStarts(): void
    {
        $context = new ArrayContext();
        $connection = $this->createMock(Connection::class);
        $connection->method('cursor')->willReturn($this->rowsGenerator());
        $connection->expects($this->once())->method('release')->willReturn(true);

        $proxy = new CursorTestProxy($context, $connection);
        $generator = $proxy->cursor('select * from t');
        $this->assertSame('a', $generator->current());

        // 游标迭代期间开启事务，游标仍应只归还自己借入的连接一次
        $context->set($proxy->getContextKey(), $connection);
        unset($generator);

        $this->assertTrue(true);
    }

    public function testTransactionCursorIsClosedBeforeCommitAndDoesNotReleaseConnection(): void
    {
        $context = new ArrayContext();
        $connection = $this->createMock(Connection::class);
        $connection->method('cursor')->willReturn($this->rowsGenerator());
        $connection->expects($this->never())->method('release');

        $proxy = new CursorTestProxy($context, $connection);
        $context->set($proxy->getContextKey(), $connection);

        $generator = $proxy->cursor('select * from t');
        $this->assertSame('a', $generator->current());

        $proxy->closeActiveCursors();
        $this->assertNull($generator->current());
        $this->assertFalse($generator->valid());
    }

    private function rowsGenerator(): Generator
    {
        yield 'a';
        yield 'b';
    }
}
