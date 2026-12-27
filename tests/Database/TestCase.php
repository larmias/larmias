<?php

declare(strict_types=1);

namespace LarmiasTest\Database;

use Closure;
use Larmias\Context\ApplicationContext;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Exceptions\PDOException;
use Larmias\Database\DbManager;
use Larmias\Database\Query\Builder\Builder;
use Larmias\Database\Query\Contracts\QueryInterface;
use Larmias\Event\ListenerProviderFactory;
use LarmiasTest\TestCase as BaseTestCase;
use Psr\EventDispatcher\ListenerProviderInterface;
use function Larmias\Support\format_exception;
use function Larmias\Support\println;

class TestCase extends BaseTestCase
{
    /**
     * @var DbManager
     */
    protected DbManager $manager;

    /**
     * SQL 监听器是否已注册.
     */
    protected static bool $queryListenerRegistered = false;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();

        // 注册不会去重：每个用例重复注册会让同一条语句被记录、打印多遍
        if (! self::$queryListenerRegistered) {
            ListenerProviderFactory::register($container->get(ListenerProviderInterface::class), $container, DbQueryExecutedListener::class);
            self::$queryListenerRegistered = true;
        }

        $this->manager = $container->get(DbManagerInterface::class);
    }

    /**
     * @return ConnectionInterface
     */
    protected function getConnection(): ConnectionInterface
    {
        return $this->manager->connection();
    }

    /**
     * @return QueryInterface
     */
    protected function newQuery(): QueryInterface
    {
        return $this->manager->newQuery($this->manager->connection());
    }

    /**
     * @return Builder
     */
    public function newBuilder(): Builder
    {
        return $this->manager->newBuilder($this->manager->connection());
    }

    /**
     * @param Closure $callback
     * @return void
     */
    protected function handleException(Closure $callback): void
    {
        try {
            $callback();
        } catch (PDOException $e) {
            println($e->getSql());
            println(format_exception($e));
        }
    }

    protected function getLastUserId(): int
    {
        return (int)$this->newQuery()->table('t_user')->orderBy('id', 'DESC')->value('id');
    }
}