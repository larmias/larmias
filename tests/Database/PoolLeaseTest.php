<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ContextInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Entity\ExecuteResult;
use Larmias\Database\Exceptions\TransactionException;
use Larmias\Database\Pool\DbPool;
use Larmias\Database\Pool\DbProxy;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_shift;

class LeaseTestProxy extends DbProxy
{
    /**
     * @var Connection[]
     */
    public array $connections = [];

    public int $borrows = 0;

    /**
     * @param ContextInterface $context
     * @param Connection[] $connections
     */
    public function __construct(ContextInterface $context, array $connections)
    {
        $this->context = $context;
        $this->config = ['name' => 'test'];
        $this->connections = $connections;
        $this->pool = Mockery::mock(DbPool::class);
        $this->pool->shouldReceive('supportsSequence')->andReturn(false);
    }

    public function setPoolMockForTest(bool $supportsSequence): void
    {
        $this->pool = Mockery::mock(DbPool::class);
        $this->pool->shouldReceive('supportsSequence')->andReturn($supportsSequence);
    }

    public function getConnection(): Connection
    {
        $contextKey = $this->getContextKey();
        if ($this->context->has($contextKey)) {
            $connection = $this->context->get($contextKey);
            if (!$connection->inTransaction()) {
                throw new TransactionException('Transaction is no longer active');
            }
            return $connection;
        }

        $this->borrows++;
        $connection = array_shift($this->connections);
        if (!$connection instanceof Connection) {
            throw new RuntimeException('no connection available');
        }

        return $connection;
    }
}

/**
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class PoolLeaseTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testQueryEventStartingTransactionReleasesBorrowedConnectionOnce(): void
    {
        $context = new ArrayContext();
        $normalReleases = 0;
        $txReleases = 0;

        $normal = $this->createMock(Connection::class);
        $normal->method('release')->willReturnCallback(function () use (&$normalReleases): bool {
            $normalReleases++;
            return true;
        });

        $transactionConnection = $this->createStatefulTransactionConnection($txReleases);

        $proxy = new LeaseTestProxy($context, [$normal, $transactionConnection]);
        $normal->expects($this->once())->method('execute')->willReturnCallback(function () use ($proxy): ExecuteResult {
            $proxy->beginTransaction();
            return new ExecuteResult(rowCount: 1);
        });

        $proxy->execute('select 1');

        $this->assertSame(2, $proxy->borrows);
        $this->assertSame(1, $normalReleases);
        $this->assertSame(0, $txReleases);
        $this->assertTrue($context->has($proxy->getContextKey()));

        $proxy->commit();

        $this->assertSame(1, $txReleases);
        $this->assertFalse($context->has($proxy->getContextKey()));
    }

    public function testQueryEventCommittingTransactionDoesNotReleaseTwice(): void
    {
        $context = new ArrayContext();
        $releases = 0;
        $connection = $this->createStatefulTransactionConnection($releases);

        $proxy = new LeaseTestProxy($context, [$connection]);
        $connection->expects($this->once())->method('execute')->willReturnCallback(function () use ($proxy): ExecuteResult {
            $proxy->commit();
            return new ExecuteResult(rowCount: 1);
        });

        $proxy->beginTransaction();
        $proxy->execute('select 1');

        $this->assertSame(1, $releases);
        $this->assertFalse($context->has($proxy->getContextKey()));
    }

    public function testQueryEventRollingBackTransactionDoesNotReleaseTwice(): void
    {
        $context = new ArrayContext();
        $releases = 0;
        $connection = $this->createStatefulTransactionConnection($releases);

        $proxy = new LeaseTestProxy($context, [$connection]);
        $connection->expects($this->once())->method('execute')->willReturnCallback(function () use ($proxy): ExecuteResult {
            $proxy->rollback();
            return new ExecuteResult(rowCount: 1);
        });

        $proxy->beginTransaction();
        $proxy->execute('select 1');

        $this->assertSame(1, $releases);
        $this->assertFalse($context->has($proxy->getContextKey()));
    }

    public function testCallPathsReleaseBorrowedConnectionOnce(): void
    {
        foreach (['execute', 'query', 'buildSql', 'getSchemaInfo'] as $method) {
            $context = new ArrayContext();
            $releases = 0;
            $connection = $this->createMock(Connection::class);
            $connection->method('release')->willReturnCallback(function () use (&$releases): bool {
                $releases++;
                return true;
            });

            $proxy = new LeaseTestProxy($context, [$connection]);

            match ($method) {
                'execute' => $proxy->execute('select 1'),
                'query' => $proxy->query('select 1'),
                'buildSql' => $proxy->buildSql('select ?', [1]),
                'getSchemaInfo' => $proxy->getSchemaInfo('users'),
            };

            $this->assertSame(1, $releases, $method . ' should release exactly once');
            $this->assertSame(1, $proxy->borrows, $method . ' should borrow exactly once');
        }
    }

    public function testSyncSequenceReleasesBorrowedConnectionOnce(): void
    {
        $context = new ArrayContext();
        $releases = 0;
        $connection = $this->createMock(Connection::class);
        $connection->method('release')->willReturnCallback(function () use (&$releases): bool {
            $releases++;
            return true;
        });

        $proxy = new LeaseTestProxy($context, [$connection]);
        $proxy->setPoolMockForTest(true);

        $proxy->syncSequence('users', 'id');

        $this->assertSame(1, $releases);
        $this->assertSame(1, $proxy->borrows);
    }

    private function createStatefulTransactionConnection(int &$releases): Connection
    {
        $connection = $this->createMock(Connection::class);
        $inTransaction = false;

        $connection->method('inTransaction')->willReturnCallback(function () use (&$inTransaction): bool {
            return $inTransaction;
        });
        $connection->method('beginTransaction')->willReturnCallback(function () use (&$inTransaction): void {
            $inTransaction = true;
        });
        $connection->method('commit')->willReturnCallback(function () use (&$inTransaction): void {
            $inTransaction = false;
        });
        $connection->method('rollback')->willReturnCallback(function () use (&$inTransaction): void {
            $inTransaction = false;
        });
        $connection->method('supportsSavepoints')->willReturn(false);
        $connection->method('release')->willReturnCallback(function () use (&$releases, &$inTransaction): bool {
            $inTransaction = false;
            $releases++;
            return true;
        });

        return $connection;
    }
}
