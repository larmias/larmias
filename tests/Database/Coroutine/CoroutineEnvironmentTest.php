<?php

declare(strict_types=1);

namespace LarmiasTest\Database\Coroutine;

use Larmias\Contracts\ContextInterface;
use Larmias\Contracts\Coroutine\CoroutineInterface;
use Larmias\Engine\Swoole\Context as SwooleContext;
use PHPUnit\Framework\Attributes\Group;
use Swoole\Coroutine;
use Swoole\Runtime;

use function array_column;
use function array_unique;
use function sprintf;

/**
 * 并发用例的前提条件：容器绑定的是 Swoole 协程上下文，且 PDO 查询在协程内会让出.
 *
 * @internal
 * @coversNothing
 */
#[Group('integration')]
class CoroutineEnvironmentTest extends CoroutineTestCase
{
    public function testContainerBindsSwooleCoroutineContext(): void
    {
        $context = $this->container()->get(ContextInterface::class);
        $this->assertInstanceOf(SwooleContext::class, $context, '并发隔离依赖 Swoole 协程上下文，当前绑定的是 ' . $context::class);

        $coroutine = $this->container()->get(CoroutineInterface::class);
        $this->assertFalse($coroutine->isCoroutine(), '测试入口下 PHPUnit 运行在协程之外');

        $this->runInCoroutine(function () use ($coroutine): void {
            $this->assertTrue($coroutine->isCoroutine());
            $this->assertGreaterThan(0, Coroutine::getCid());
        });
    }

    public function testCoroutineContextIsNotInheritedByChildCoroutines(): void
    {
        $this->runInCoroutine(function (): void {
            $context = $this->container()->get(ContextInterface::class);
            $context->set('co.env.marker', 'parent');
            $seen = $this->runInChild(fn (): mixed => $context->get('co.env.marker', 'none'));

            $this->assertFalse($seen['timed_out']);
            $this->assertSame('none', $seen['result'], '子协程不应继承父协程上下文，否则事务连接会被多个协程共享');
            $this->assertSame('parent', $context->get('co.env.marker'));
        });
    }

    public function testPdoQueryYieldsToOtherCoroutines(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $this->note(sprintf('hook flags=0x%x (HOOK_ALL=0x%x)', Runtime::getHookFlags(), SWOOLE_HOOK_ALL));

            // 子协程先睡眠再查询：只有父协程的 SLEEP 查询让出时，它才有机会在查询结束前跑完
            $resumed = false;
            Coroutine::create(function () use (&$resumed): void {
                Coroutine::sleep(0.05);
                $resumed = true;
            });

            $this->connectionId($proxy);
            $proxy->query('SELECT SLEEP(0.3) AS s');

            $this->assertTrue($resumed, 'PDO 查询期间其它协程没有得到调度：协程钩子未生效，并发用例无法暴露交错问题');
        });
    }

    public function testPooledConnectionIsDedicatedToOneCoroutine(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->makeProxy(['pool' => ['max_active' => 2, 'wait_timeout' => 3.0]]);

            $results = $this->runConcurrently(4, fn (): int => $this->connectionId($proxy));
            $this->assertSame([], $this->errorsOf($results));
            $this->assertCount(4, $results);

            $ids = array_column($results, 'result');
            $this->assertCount(2, array_unique($ids), 'max_active=2 时 4 个并发协程只应看到 2 条物理连接');
            $this->assertPoolBalanced($proxy);
        });
    }

    public function testPdoConnectionIdMatchesRecorderConnectionObject(): void
    {
        $this->runInCoroutine(function (): void {
            $proxy = $this->proxy;
            $cid = Coroutine::getCid();
            $proxy->beginTransaction();
            $id = $this->connectionId($proxy);
            $objectId = $proxy->recorder->lastConnectionOf($cid);
            $proxy->commit();

            $this->assertNotSame(0, $objectId);
            $this->assertSame([$objectId], $proxy->recorder->connectionsOf($cid));
            $this->assertGreaterThan(0, $id);
        });
    }
}
