<?php

declare(strict_types=1);

namespace Larmias\Database;

use Larmias\Database\Query\Builder\PgsqlBuilder;
use Larmias\Database\Query\Builder\SqliteBuilder;
use Larmias\Database\Query\Contracts\QueryInterface;
use Larmias\Database\Query\Query;
use Larmias\Database\Contracts\QueryInterface as BaseQueryInterface;
use Larmias\Database\Model\Contracts\QueryInterface as ModelQueryInterface;
use Larmias\Database\Model\Query as ModelQuery;
use Psr\EventDispatcher\EventDispatcherInterface;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Query\Builder\MysqlBuilder;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Pool\DbProxy;
use Closure;
use RuntimeException;
use Throwable;
use function class_exists;
use function Larmias\Collection\data_get;
use function Larmias\Support\throw_unless;

class DbManager implements DbManagerInterface
{
    /**
     * 数据库配置
     * @var array
     */
    protected array $config = [];

    /**
     * @var ConnectionInterface[]
     */
    protected array $proxies = [];

    /**
     * @var EventDispatcherInterface
     */
    protected EventDispatcherInterface $eventDispatcher;

    /**
     * @param ContainerInterface $container
     * @param array $config
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->setConfig($config);
    }

    /**
     * 获取数据库连接
     * @param string|null $name
     * @return ConnectionInterface
     * @throws Throwable
     */
    public function connection(?string $name = null): ConnectionInterface
    {
        $connections = $this->config['connections'] ?? [];
        $name = $name ?: ($this->config['default'] ?? 'default');

        if (!isset($this->proxies[$name])) {
            throw_unless(isset($connections[$name]), RuntimeException::class, 'config not set:' . $name);
            $connections[$name]['name'] = $name;
            $proxy = new DbProxy($this->container, $connections[$name]);
            $proxy->setEventDispatcher($this->getEventDispatcher());
            $this->proxies[$name] = $proxy;
        }

        return $this->proxies[$name];
    }

    /**
     * Register a callback after all active database transactions commit.
     *
     * @param Closure $callback
     * @return bool
     */
    public function afterCommit(Closure $callback): bool
    {
        $transactions = [];
        foreach ($this->proxies as $proxy) {
            if ($proxy instanceof DbProxy && $proxy->hasActiveTransaction()) {
                $transactions[] = $proxy;
            }
        }

        if ($transactions === []) {
            return false;
        }

        $remaining = count($transactions);
        $afterCommit = static function () use (&$remaining, $callback): void {
            if ($remaining <= 0) {
                return;
            }

            $remaining--;
            if ($remaining === 0) {
                $callback();
            }
        };
        $onRollback = static function () use (&$remaining): void {
            $remaining = -1;
        };

        foreach ($transactions as $transaction) {
            $transaction->afterCommit($afterCommit, $onRollback);
        }

        return true;
    }

    /**
     * 实例化查询
     * @param ConnectionInterface $connection
     * @return QueryInterface
     */
    public function newQuery(ConnectionInterface $connection): QueryInterface
    {
        /** @var QueryInterface $query */
        $query = $this->newQueryByName($connection, 'query_class', Query::class);
        return $query;
    }

    /**
     * 实例化模型查询
     * @param ConnectionInterface $connection
     * @return ModelQueryInterface
     */
    public function newModelQuery(ConnectionInterface $connection): ModelQueryInterface
    {
        /** @var ModelQueryInterface $query */
        $query = $this->newQueryByName($connection, 'model_query_class', ModelQuery::class);
        return $query;
    }

    /**
     * 实例化基础查询
     * @param ConnectionInterface $connection
     * @param string $name
     * @param string $defaultQueryClass
     * @return BaseQueryInterface
     */
    protected function newQueryByName(ConnectionInterface $connection, string $name, string $defaultQueryClass): BaseQueryInterface
    {
        $queryClass = $connection->getConfig($name, $defaultQueryClass);
        if (!class_exists($queryClass)) {
            throw new RuntimeException('query class not exists:' . $queryClass);
        }

        /** @var BaseQueryInterface $query */
        $query = new $queryClass();
        $query->setConnection($connection);
        $query->setBuilder($this->newBuilder($connection));
        return $query;
    }

    /**
     * 实例化构造器
     * @param ConnectionInterface $connection
     * @return BuilderInterface
     */
    public function newBuilder(ConnectionInterface $connection): BuilderInterface
    {
        $builderClass = $connection->getConfig('builder_class', '');
        if (!$builderClass) {
            $builderClass = match ($connection->getConfig('type')) {
                'mysql' => MysqlBuilder::class,
                'sqlite' => SqliteBuilder::class,
                'pgsql', 'postgres', 'postgresql' => PgsqlBuilder::class,
                default => '',
            };
        }

        if (!$builderClass || !class_exists($builderClass)) {
            throw new RuntimeException('builder class not exists:' . $builderClass);
        }

        return new $builderClass();
    }

    /**
     * @return EventDispatcherInterface
     */
    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    /**
     * @param EventDispatcherInterface $eventDispatcher
     * @return DbManagerInterface
     */
    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): DbManagerInterface
    {
        $this->eventDispatcher = $eventDispatcher;
        return $this;
    }

    /**
     * 获取数据库配置
     * @param string|null $name
     * @param mixed|null $default
     * @return mixed
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        return data_get($this->config, $name, $default);
    }

    /**
     * 设置数据库配置
     * @param array $config
     * @return DbManagerInterface
     */
    public function setConfig(array $config): DbManagerInterface
    {
        $this->config = $config;
        return $this;
    }

    /**
     * Manager __call.
     * @param string $name
     * @param array $args
     * @return mixed
     * @throws Throwable
     */
    public function __call(string $name, array $args): mixed
    {
        return call_user_func_array([$this->newQuery($this->connection()), $name], $args);
    }
}
