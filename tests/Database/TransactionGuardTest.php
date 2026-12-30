<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineCallableInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Database\Connections\Connection;
use Larmias\Database\Pool\DbPool;
use Larmias\Database\Pool\DbProxy;
use Mockery;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_reverse;

/**
 * 协程桩：只记录 defer 回调，由测试决定何时"协程结束".
 */
class GuardCoroutineStub implements CoroutineInterface
{
    /**
     * @var array<int, callable>
     */
    public array $deferred = [];

    public function __construct(private readonly bool $coroutine = true)
    {
    }

    public function create(callable $callable, ...$params): CoroutineCallableInterface
    {
        throw new RuntimeException('not supported');
    }

    public function id(): int
    {
        return 1;
    }

    public function pid(?int $id = null): int
    {
        return 0;
    }

    public function set(array $config): void
    {
    }

    public function defer(callable $callable): void
    {
        $this->deferred[] = $callable;
    }

    /**
     * 模拟协程结束：按后注册先执行的顺序跑完所有 defer.
     */
    public function finish(): void
    {
        $callbacks = array_reverse($this->deferred);
        $this->deferred = [];
        foreach ($callbacks as $callback) {
            $callback();
        }
    }

    public function yield(mixed $value = null): mixed
    {
        throw new RuntimeException('not supported');
    }

    public function resume(int $id, mixed ...$params): mixed
    {
        throw new RuntimeException('not supported');
    }

    public function isCoroutine(): bool
    {
        return $this->coroutine;
    }

    public function isFiber(): bool
    {
        return false;
    }

    public function isTrueAsync(): bool
    {
        return $this->isCoroutine() && ! $this->isFiber();
    }
}

class GuardTestProxy extends DbProxy
{
    public function __construct(ContextInterface $context, CoroutineInterface $coroutine, private readonly Connection $connection)
    {
        $this->context = $context;
        $this->coroutine = $coroutine;
        $this->config = ['name' => 'test'];
        $this->pool = Mockery::mock(DbPool::class);
        $this->pool->shouldReceive('supportsSequence')->andReturn(false);
    }

    public function getConnection(): Connection
    {
        return $this->connection;
    }
}

/**
 * 协程结束时仍未提交或回滚的事务由 defer 兜底回滚并归还连接.
 *
 * @internal
 * @coversNothing
 */
#[Group('unit')]
class TransactionGuardTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function testOpenTransactionIsRolledBackWhenCoroutineEnds(): void
    {
        $calls = [];
        [$proxy, $coroutine, $context] = $this->newProxy($calls);

        $proxy->beginTransaction();
        $this->assertSame(['begin'], $calls);
        $this->assertCount(1, $coroutine->deferred);

        $coroutine->finish();

        $this->assertSame(['begin', 'rollback', 'release'], $calls);
        $this->assertFalse($proxy->hasActiveTransaction());
        $this->assertFalse($context->has($proxy->getContextKey()));
        $this->assertFalse($context->has($proxy->getTransactionContextKey()));
    }

    public function testNestedTransactionIsFullyRolledBackWhenCoroutineEnds(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls, true);

        $proxy->beginTransaction();
        $proxy->beginTransaction();
        $coroutine->finish();

        $this->assertSame(['begin', 'begin', 'rollback', 'rollback', 'release'], $calls);
        $this->assertFalse($proxy->hasActiveTransaction());
    }

    public function testCommittedTransactionIsNotTouchedWhenCoroutineEnds(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls);

        $proxy->beginTransaction();
        $proxy->commit();
        $coroutine->finish();

        $this->assertSame(['begin', 'commit', 'release'], $calls);
        $this->assertSame([], $coroutine->deferred);
    }

    public function testRolledBackTransactionIsNotTouchedWhenCoroutineEnds(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls);

        $proxy->beginTransaction();
        $proxy->rollback();
        $coroutine->finish();

        $this->assertSame(['begin', 'rollback', 'release'], $calls);
    }

    public function testRollbackCallbacksRunWhenCoroutineEndsWithOpenTransaction(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls);
        $ran = [];

        $proxy->beginTransaction();
        $proxy->afterCommit(static function () use (&$ran): void {
            $ran[] = 'commit';
        }, static function () use (&$ran): void {
            $ran[] = 'rollback';
        });
        $coroutine->finish();

        $this->assertSame(['rollback'], $ran);
    }

    public function testGuardSwallowsRollbackFailureAndStillReleasesConnection(): void
    {
        $calls = [];
        [$proxy, $coroutine, $context] = $this->newProxy($calls, false, static function (): void {
            throw new RuntimeException('connection lost');
        });

        $proxy->beginTransaction();
        $coroutine->finish();

        // 自定义的 rollback 桩不记录调用：失败路径关闭连接并归还，异常不外抛
        $this->assertSame(['begin', 'close', 'release'], $calls);
        $this->assertFalse($proxy->hasActiveTransaction());
        $this->assertFalse($context->has($proxy->getContextKey()));
    }

    public function testEachTransactionGetsItsOwnGuard(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls);

        $proxy->beginTransaction();
        $proxy->commit();
        $proxy->beginTransaction();
        $this->assertCount(2, $coroutine->deferred);
        $coroutine->finish();

        $this->assertSame(['begin', 'commit', 'release', 'begin', 'rollback', 'release'], $calls);
    }

    public function testNoGuardIsRegisteredOutsideCoroutine(): void
    {
        $calls = [];
        [$proxy, $coroutine] = $this->newProxy($calls, false, null, false);

        $proxy->beginTransaction();

        $this->assertSame([], $coroutine->deferred);
    }

    /**
     * 创建被测代理：上下文、协程桩与记录调用的连接 mock.
     *
     * @param array<int, string> $calls 连接上发生过的调用，按引用写回
     * @return array{0: GuardTestProxy, 1: GuardCoroutineStub, 2: ContextInterface}
     */
    private function newProxy(array &$calls, bool $savepoints = false, ?callable $onRollback = null, bool $coroutineMode = true): array
    {
        $context = new ArrayContext();
        $coroutine = new GuardCoroutineStub($coroutineMode);
        $inTransaction = false;

        $connection = $this->createMock(Connection::class);
        $connection->method('supportsSavepoints')->willReturn($savepoints);
        $connection->method('inTransaction')->willReturnCallback(static function () use (&$inTransaction): bool {
            return $inTransaction;
        });
        $connection->method('beginTransaction')->willReturnCallback(static function () use (&$calls, &$inTransaction): void {
            $calls[] = 'begin';
            $inTransaction = true;
        });
        $connection->method('commit')->willReturnCallback(static function () use (&$calls, &$inTransaction, $savepoints): void {
            $calls[] = 'commit';
            $inTransaction = $inTransaction && $savepoints;
        });
        $connection->method('rollback')->willReturnCallback($onRollback ?? static function () use (&$calls, &$inTransaction, $savepoints): void {
            $calls[] = 'rollback';
            $inTransaction = $inTransaction && $savepoints;
        });
        $connection->method('close')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'close';
            return true;
        });
        $connection->method('release')->willReturnCallback(static function () use (&$calls): bool {
            $calls[] = 'release';
            return true;
        });

        return [new GuardTestProxy($context, $coroutine, $connection), $coroutine, $context];
    }
}
