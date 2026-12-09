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
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();
        $container = ApplicationContext::getContainer();
        ListenerProviderFactory::register($container->get(ListenerProviderInterface::class), $container, DbQueryExecutedListener::class);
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