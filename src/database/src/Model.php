<?php

declare(strict_types=1);

namespace Larmias\Database;

use Closure;
use JsonSerializable;
use Larmias\Contracts\Arrayable;
use Larmias\Contracts\Jsonable;
use Larmias\Database\Contracts\ConnectionInterface;
use Larmias\Database\Contracts\DbManagerInterface;
use Larmias\Database\Model\Collection;
use Larmias\Database\Model\Concerns\Attribute;
use Larmias\Database\Model\Concerns\AutoWriteData;
use Larmias\Database\Model\Concerns\Conversion;
use Larmias\Database\Model\Concerns\EagerLoading;
use Larmias\Database\Model\Concerns\ModelEvent;
use Larmias\Database\Model\Concerns\ModelHelpers;
use Larmias\Database\Model\Concerns\MorphMap;
use Larmias\Database\Model\Concerns\RelationShip;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\ModelInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use ReturnTypeWillChange;
use RuntimeException;
use Stringable;

use function array_diff;
use function Larmias\Support\class_basename;
use function method_exists;
use function str_contains;

/**
 * @mixin ModelIDE
 * @phpstan-consistent-constructor
 */
abstract class Model implements ModelInterface, Arrayable, Jsonable, Stringable, JsonSerializable
{
    use Attribute;
    use Conversion;
    use AutoWriteData;
    use RelationShip;
    use EagerLoading;
    use ModelHelpers;
    use MorphMap;
    use ModelEvent;

    /**
     * 主键.
     */
    protected string $primaryKey = 'id';

    /**
     * 主键是否自增.
     */
    protected bool $incrementing = true;

    protected DbManagerInterface $manager;

    /**
     * @var Closure[]
     */
    protected static array $maker = [];

    /**
     * 数据表名称.
     */
    protected ?string $name = null;

    /**
     * 数据表名.
     */
    protected ?string $table = null;

    /**
     * 默认连接.
     */
    protected ?string $connection = null;

    /**
     * 数据是否存在.
     */
    protected bool $exists = false;

    /**
     * 全局查询作用域
     * @var array<mixed>
     */
    protected array $globalScope = [];

    /**
     * @param array<mixed> $data
     */
    public function __construct(array $data = [])
    {
        if ($this->name === null) {
            $this->name = class_basename(static::class);
        }

        foreach (static::$maker as $maker) {
            $maker($this);
        }

        if (method_exists($this, 'initialize')) {
            $this->initialize();
        }

        $this->data($data);
    }

    /**
     * Model __call.
     * @param array<mixed> $args
     * @return mixed
     */
    public function __call(string $name, array $args)
    {
        return $this->newQuery()->{$name}(...$args);
    }

    /**
     * Model __callStatic.
     * @param array<mixed> $args
     * @return mixed
     */
    public static function __callStatic(string $name, array $args)
    {
        return call_user_func_array([static::query(), $name], $args);
    }

    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }

    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    public function __isset(string $name): bool
    {
        return $this->hasAttribute($name);
    }

    public function __unset(string $name): void
    {
        $this->removeAttribute($name);
    }

    public static function maker(Closure $maker): void
    {
        static::$maker[] = $maker;
    }

    public function setManager(DbManagerInterface $manager): void
    {
        $this->manager = $manager;
    }

    /**
     * 实例化模型.
     * @param array<mixed> $data
     */
    public static function make(array $data = []): static
    {
        $class = static::class;
        return new $class($data);
    }

    /**
     * 按当前模型上下文创建新实例（保留具体类、表名、连接与管理器）.
     * @param array<mixed> $data
     */
    public function newInstance(array $data = []): static
    {
        $instance = clone $this;
        $instance->data = [];
        $instance->origin = [];
        $instance->relations = [];
        $instance->get = [];
        $instance->changes = [];
        $instance->wasRecentlyCreated = false;
        $instance->exists = false;
        $instance->relationAttrCache = [];
        $instance->withEvent = true;
        if (property_exists($instance, 'withTrashed')) {
            $instance->withTrashed = false;
        }
        if (property_exists($instance, 'forceDelete')) {
            $instance->forceDelete = false;
        }
        $instance->data($data);

        return $instance;
    }

    /**
     * 创建数据.
     * @param array<mixed> $data
     */
    public static function create(array $data): static
    {
        $class = static::class;
        $model = new $class();
        $model->save($data);
        return $model;
    }

    /**
     * 删除数据.
     * @param array<mixed>|Closure|int|string $id
     */
    public static function destroy(array|Closure|int|string $id, bool $forceDelete = false): bool
    {
        if ($id === [] || $id === '') {
            return false;
        }

        $query = static::query();

        if ($id instanceof Closure) {
            $query->where($id);
        } else {
            if (is_numeric($id)) {
                $id = [$id];
            } elseif (is_string($id)) {
                $id = str_contains($id, ',') ? explode(',', $id) : [$id];
            }
            $query->whereIn($query->getPrimaryKey(), $id);
        }

        $resultSet = $query->get();

        /** @var Model $item */
        foreach ($resultSet as $item) {
            if (method_exists($item, 'forceDelete')) {
                $item->forceDelete($forceDelete);
            }
            $item->delete();
        }

        return true;
    }

    /**
     * 保存数据.
     * @param array<mixed> $data
     */
    public function save(array $data = []): bool
    {
        $this->setAttributes($data);
        $this->wasRecentlyCreated = false;
        $this->changes = [];

        return $this->whenFireEvent(['saving', 'saved'], function (Closure $before, Closure $after) {
            if (! $before()) {
                return false;
            }

            $result = $this->isExists() ? $this->updateData() : $this->insertData();

            if ($result) {
                $after();
                $this->refreshOrigin();
            }

            return $result;
        });
    }

    /**
     * 删除模型数据.
     */
    public function delete(): bool
    {
        if (! $this->isExists()) {
            return false;
        }

        return $this->whenFireEvent(['deleting', 'deleted'], function (Closure $before, Closure $after) {
            if (! $before()) {
                return false;
            }

            $result = $this->newQuery()->delete() > 0;

            if ($result) {
                $this->setExists(false);
                $after();
            }

            return $result;
        });
    }

    /**
     * 生成唯一id.
     */
    public function generateUniqueId(): string
    {
        throw new RuntimeException('Method not implemented.');
    }

    /**
     * 获取更新条件.
     * @return array<mixed>
     */
    public function getWhere(): array
    {
        $where = [];
        $primaryKey = $this->getPrimaryKey();
        if (isset($this->origin[$primaryKey])) {
            $where[$primaryKey] = $this->origin[$primaryKey];
        }
        return $where;
    }

    /**
     * 实例化查询.
     */
    public static function query(): QueryInterface
    {
        return static::make()->newQuery();
    }

    /**
     * 设置不使用的全局查询作用域
     * @param null|array<mixed>|string $scope
     */
    public static function withoutGlobalScope(array|string|null $scope = null): QueryInterface
    {
        return static::make()->newQuery($scope);
    }

    /**
     * 实例化查询.
     * @param null|array<mixed>|string $scope
     */
    public function newQuery(array|string|null $scope = []): QueryInterface
    {
        $query = $this->manager->newModelQuery($this->getConnection());
        $query->name($this->name)->setPrimaryKey($this->getPrimaryKey())
            ->setModel($this);

        if ($this->table) {
            $query->table($this->table);
        }

        if (property_exists($this, 'withTrashed') && ! $this->withTrashed && method_exists($this, 'withNoTrashed')) {
            $this->withNoTrashed($query);
        }

        if ($scope !== null) {
            $globalScope = array_diff($this->globalScope, is_string($scope) ? explode(',', $scope) : $scope);
            $query->scope($globalScope);
        }

        return $query;
    }

    public function getConnection(): ConnectionInterface
    {
        return $this->manager->connection($this->connection);
    }

    /**
     * @param array<mixed> $events
     */
    public function whenFireEvent(array $events, Closure $handler): mixed
    {
        return $handler(function () use ($events) {
            return $this->fireEvent($events[0]);
        }, function () use ($events) {
            return $this->fireEvent($events[1]);
        });
    }

    /**
     * 获取主键key.
     */
    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    /**
     * 设置主键key.
     */
    public function setPrimaryKey(string $primaryKey): self
    {
        $this->primaryKey = $primaryKey;
        return $this;
    }

    /**
     * 获取当前模型数据是否存在.
     */
    public function isExists(): bool
    {
        return $this->exists;
    }

    /**
     * 设置当前模型数据是否存在.
     */
    public function setExists(bool $exists): self
    {
        $this->exists = $exists;
        return $this;
    }

    /**
     * 实例化集合.
     */
    public function newCollection(mixed $items = []): CollectionInterface
    {
        return new Collection($items);
    }

    // ArrayAccess
    #[ReturnTypeWillChange]
    public function offsetSet($offset, $value): void
    {
        $this->setAttribute($offset, $value);
    }

    #[ReturnTypeWillChange]
    public function offsetExists($offset): bool
    {
        return $this->__isset($offset);
    }

    #[ReturnTypeWillChange]
    public function offsetUnset($offset): void
    {
        $this->__unset($offset);
    }

    #[ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->getAttribute($offset);
    }

    /**
     * 新增数据.
     */
    protected function insertData(): bool
    {
        return $this->whenFireEvent(['creating', 'created'], function (Closure $before, Closure $after) {
            if (! $before()) {
                return false;
            }

            $query = $this->newQuery();

            if ($this->incrementing) {
                $data = $this->filterWritableData($this->data);
                $id = $query->data($data)->insertGetId();
                $exists = ! empty($id);
            } else {
                $id = $this->getPrimaryValue() ?? $this->generateUniqueId();
                $this->setAttribute($this->getPrimaryKey(), $id);
                $data = $this->filterWritableData($this->data);
                $exists = $query->data($data)->insert() > 0;
            }

            if ($exists) {
                $primaryKey = $this->getPrimaryKey();
                if (! isset($this->data[$primaryKey]) || ! $this->data[$primaryKey]) {
                    $this->setDataValue($primaryKey, $id);
                }
                $this->changes = $data;
                $this->wasRecentlyCreated = true;
                $after();
            }

            $this->setExists($exists);

            return $exists;
        });
    }

    /**
     * 修改数据.
     */
    protected function updateData(): bool
    {
        return $this->whenFireEvent(['updating', 'updated'], function (Closure $before, Closure $after) {
            if (empty($this->filterWritableData($this->getChangedData()))) {
                return true;
            }

            if (! $before()) {
                return false;
            }

            // updating 事件可能修改属性，写入前重新计算待更新数据
            /** @var array<mixed> $data */
            $data = $this->filterWritableData($this->getChangedData());

            if (empty($data)) {
                return true;
            }

            $result = $this->newQuery()->data($data)->update() > 0;

            if ($result) {
                $this->changes = $data;
            }

            $after();

            return $result;
        });
    }
}
