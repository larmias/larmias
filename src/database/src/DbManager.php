<?php

declare(strict_types=1);

namespace Larmias\Database;

use Closure;
use Larmias\Contracts\ContainerInterface;
use Larmias\Database\Contracts\BuilderInterface;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Contracts\QueryInterface as BaseQueryInterface;
use Larmias\Database\Model\Contracts\QueryInterface as ModelQueryInterface;
use Larmias\Database\Model\Query as ModelQuery;
use Larmias\Database\Pool\DbProxy;
use Larmias\Database\Query\Builder\MysqlBuilder;
use Larmias\Database\Query\Builder\PgsqlBuilder;
use Larmias\Database\Query\Builder\SqliteBuilder;
use Larmias\Database\Query\Contracts\QueryInterface;
use Larmias\Database\Query\Query;
use Psr\EventDispatcher\EventDispatcherInterface;
use RuntimeException;
use Throwable;

use function class_exists;
use function Larmias\Collection\data_get;
use function Larmias\Support\throw_unless;

class DbManager implements DbManagerInterface
{
    /**
     * 数据库配置.
     * @var array<mixed>
     */
    protected array $config = [];

    /**
     * @var ConnectionInterface[]
     */
    protected array $proxies = [];

    protected EventDispatcherInterface $eventDispatcher;

    /**
     * @param array<mixed> $config
     */
    public function __construct(protected ContainerInterface $container, array $config = [])
    {
        $this->setConfig($config);
    }

    /**
     * Manager __call.
     * @param array<mixed> $args
     * @throws Throwable
     */
    public function __call(string $name, array $args): mixed
    {
        return call_user_func_array([$this->newQuery($this->connection()), $name], $args);
    }

    /**
     * 获取数据库连接.
     * @throws Throwable
     */
    public function connection(?string $name = null): ConnectionInterface
    {
        $connections = $this->config['connections'] ?? [];
        $name = $name ?: ($this->config['default'] ?? 'default');

        if (! isset($this->proxies[$name])) {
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

            --$remaining;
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
     * 实例化查询.
     */
    public function newQuery(ConnectionInterface $connection): QueryInterface
    {
        $query = $this->newQueryByName($connection, 'query_class', Query::class);
        if (! $query instanceof QueryInterface) {
            throw new RuntimeException('query class must implement ' . QueryInterface::class);
        }

        return $query;
    }

    /**
     * 实例化模型查询.
     */
    public function newModelQuery(ConnectionInterface $connection): ModelQueryInterface
    {
        $query = $this->newQueryByName($connection, 'model_query_class', ModelQuery::class);
        if (! $query instanceof ModelQueryInterface) {
            throw new RuntimeException('model query class must implement ' . ModelQueryInterface::class);
        }

        return $query;
    }

    /**
     * 实例化构造器.
     */
    public function newBuilder(ConnectionInterface $connection): BuilderInterface
    {
        $builderClass = $connection->getConfig('builder_class', '');
        if (! $builderClass) {
            $builderClass = match ($connection->getConfig('type')) {
                'mysql' => MysqlBuilder::class,
                'sqlite' => SqliteBuilder::class,
                'pgsql', 'postgres', 'postgresql' => PgsqlBuilder::class,
                default => '',
            };
        }

        if (! $builderClass || ! class_exists($builderClass)) {
            throw new RuntimeException('builder class not exists:' . $builderClass);
        }

        return new $builderClass();
    }

    public function getEventDispatcher(): EventDispatcherInterface
    {
        return $this->eventDispatcher;
    }

    public function setEventDispatcher(EventDispatcherInterface $eventDispatcher): DbManagerInterface
    {
        $this->eventDispatcher = $eventDispatcher;
        return $this;
    }

    /**
     * 获取数据库配置.
     */
    public function getConfig(?string $name = null, mixed $default = null): mixed
    {
        return data_get($this->config, $name, $default);
    }

    /**
     * 设置数据库配置.
     * @param array<mixed> $config
     */
    public function setConfig(array $config): DbManagerInterface
    {
        $this->config = $config;
        return $this;
    }

    /**
     * 实例化基础查询.
     */
    protected function newQueryByName(ConnectionInterface $connection, string $name, string $defaultQueryClass): BaseQueryInterface
    {
        $queryClass = $connection->getConfig($name, $defaultQueryClass);
        if (! class_exists($queryClass)) {
            throw new RuntimeException('query class not exists:' . $queryClass);
        }

        /** @var BaseQueryInterface $query */
        $query = new $queryClass();
        $query->setConnection($connection);
        $query->setBuilder($this->newBuilder($connection));
        return $query;
    }
}
