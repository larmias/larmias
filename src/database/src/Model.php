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
use Larmias\Database\Model\Concerns\Conversion;
use Larmias\Database\Model\Concerns\EagerLoading;
use Larmias\Database\Model\Concerns\ModelEvent;
use Larmias\Database\Model\Concerns\ModelHelpers;
use Larmias\Database\Model\Concerns\MorphMap;
use Larmias\Database\Model\Concerns\RelationShip;
use Larmias\Database\Model\Concerns\AutoWriteData;
use Larmias\Database\Model\Contracts\CollectionInterface;
use Larmias\Database\Model\Contracts\ModelInterface;
use Larmias\Database\Model\Contracts\QueryInterface;
use RuntimeException;
use Stringable;
use function array_diff;
use function Larmias\Support\class_basename;
use function method_exists;
use function str_contains;

/**
 * @mixin ModelIDE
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
     * 主键
     * @var string
     */
    protected string $primaryKey = 'id';

    /**
     * 主键是否自增
     * @var bool
     */
    protected bool $incrementing = true;

    /**
     * @var DbManagerInterface
     */
    protected DbManagerInterface $manager;

    /**
     * @var Closure[]
     */
    protected static array $maker = [];

    /**
     * 数据表名称
     * @var string|null
     */
    protected ?string $name = null;

    /**
     * 数据表名
     * @var string|null
     */
    protected ?string $table = null;

    /**
     * 默认连接
     * @var string|null
     */
    protected ?string $connection = null;

    /**
     * 数据是否存在
     * @var bool
     */
    protected bool $exists = false;

    /**
     * 全局查询作用域
     * @var array
     */
    protected array $globalScope = [];

    /**
     * @param array $data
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
     * @param Closure $maker
     * @return void
     */
    public static function maker(Closure $maker): void
    {
        static::$maker[] = $maker;
    }

    /**
     * @param DbManagerInterface $manager
     */
    public function setManager(DbManagerInterface $manager): void
    {
        $this->manager = $manager;
    }

    /**
     * 实例化模型
     * @param array $data
     * @return static
     */
    public static function make(array $data = []): static
    {
        return new static($data);
    }

    /**
     * 创建数据
     * @param array $data
     * @return static
     */
    public static function create(array $data): static
    {
        $model = new static();
        $model->save($data);
        return $model;
    }

    /**
     * 删除数据
     * @param array|string|int|Closure $id
     * @param bool $forceDelete
     * @return bool
     */
    public static function destroy(array|string|int|Closure $id, bool $forceDelete = false): bool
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
            } else if (is_string($id)) {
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
     * 保存数据
     * @param array $data
     * @return bool
     */
    public function save(array $data = []): bool
    {
        $this->setAttributes($data);
        $this->wasRecentlyCreated = false;
        $this->changes = [];

        return $this->whenFireEvent(['saving', 'saved'], function (Closure $before, Closure $after) {
            if (!$before()) {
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
     * 删除模型数据
     * @return bool
     */
    public function delete(): bool
    {
        if (!$this->isExists()) {
            return false;
        }

        return $this->whenFireEvent(['deleting', 'deleted'], function (Closure $before, Closure $after) {
            if (!$before()) {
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
     * 新增数据
     * @return bool
     */
    protected function insertData(): bool
    {
        return $this->whenFireEvent(['creating', 'created'], function (Closure $before, Closure $after) {
            if (!$before()) {
                return false;
            }

            $query = $this->newQuery();

            if ($this->incrementing) {
                $data = $this->filterWritableData($this->data);
                $id = $query->data($data)->insertGetId();
                $exists = !empty($id);
            } else {
                $id = $this->getPrimaryValue() ?? $this->generateUniqueId();
                $this->setAttribute($this->getPrimaryKey(), $id);
                $data = $this->filterWritableData($this->data);
                $exists = $query->data($data)->insert() > 0;
            }

            if ($exists) {
                $primaryKey = $this->getPrimaryKey();
                if (!isset($this->data[$primaryKey]) || !$this->data[$primaryKey]) {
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
     * 生成唯一id
     * @return string
     */
    public function generateUniqueId(): string
    {
        throw new RuntimeException('Method not implemented.');
    }

    /**
     * 修改数据
     */
    protected function updateData(): bool
    {
        return $this->whenFireEvent(['updating', 'updated'], function (Closure $before, Closure $after) {
            if (empty($this->filterWritableData($this->getChangedData()))) {
                return true;
            }

            if (!$before()) {
                return false;
            }

            // updating 事件可能修改属性，写入前重新计算待更新数据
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

    /**
     * 获取更新条件
     * @return array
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
     * 实例化查询
     * @return QueryInterface
     */
    public static function query(): QueryInterface
    {
        return static::make()->newQuery();
    }

    /**
     * 设置不使用的全局查询作用域
     * @param array|string|null $scope
     * @return QueryInterface
     */
    public static function withoutGlobalScope(array|string|null $scope = null): QueryInterface
    {
        return static::make()->newQuery($scope);
    }

    /**
     * 实例化查询
     * @param array|string|null $scope
     * @return QueryInterface
     */
    public function newQuery(array|string|null $scope = []): QueryInterface
    {
        $query = $this->manager->newModelQuery($this->getConnection());
        $query->name($this->name)->setPrimaryKey($this->getPrimaryKey())
            ->setModel($this);

        if ($this->table) {
            $query->table($this->table);
        }

        if (property_exists($this, 'withTrashed') && !$this->withTrashed && method_exists($this, 'withNoTrashed')) {
            $this->withNoTrashed($query);
        }

        if ($scope !== null) {
            $globalScope = array_diff($this->globalScope, is_string($scope) ? explode(',', $scope) : $scope);
            $query->scope($globalScope);
        }

        return $query;
    }

    /**
     * @return ConnectionInterface
     */
    public function getConnection(): ConnectionInterface
    {
        return $this->manager->connection($this->connection);
    }

    /**
     * @param array $events
     * @param Closure $handler
     * @return mixed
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
     * Model __call.
     * @param string $name
     * @param array $args
     * @return mixed
     */
    public function __call(string $name, array $args)
    {
        return $this->newQuery()->{$name}(...$args);
    }

    /**
     * Model __callStatic.
     * @param string $name
     * @param array $args
     * @return mixed
     */
    public static function __callStatic(string $name, array $args)
    {
        return call_user_func_array([static::query(), $name], $args);
    }

    /**
     * 获取主键key
     * @return string
     */
    public function getPrimaryKey(): string
    {
        return $this->primaryKey;
    }

    /**
     * 设置主键key
     * @param string $primaryKey
     * @return self
     */
    public function setPrimaryKey(string $primaryKey): self
    {
        $this->primaryKey = $primaryKey;
        return $this;
    }

    /**
     * 获取当前模型数据是否存在
     * @return bool
     */
    public function isExists(): bool
    {
        return $this->exists;
    }

    /**
     * 设置当前模型数据是否存在
     * @param bool $exists
     * @return self
     */
    public function setExists(bool $exists): self
    {
        $this->exists = $exists;
        return $this;
    }

    /**
     * 实例化集合
     * @param mixed $items
     * @return CollectionInterface
     */
    public function newCollection(mixed $items = []): CollectionInterface
    {
        return new Collection($items);
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get(string $name): mixed
    {
        return $this->getAttribute($name);
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set(string $name, mixed $value): void
    {
        $this->setAttribute($name, $value);
    }

    /**
     * @param string $name
     * @return bool
     */
    public function __isset(string $name): bool
    {
        return $this->hasAttribute($name);
    }

    /**
     * @param string $name
     * @return void
     */
    public function __unset(string $name): void
    {
        $this->removeAttribute($name);
    }

    // ArrayAccess
    #[\ReturnTypeWillChange]
    public function offsetSet($offset, $value): void
    {
        $this->setAttribute($offset, $value);
    }

    #[\ReturnTypeWillChange]
    public function offsetExists($offset): bool
    {
        return $this->__isset($offset);
    }

    #[\ReturnTypeWillChange]
    public function offsetUnset($offset): void
    {
        $this->__unset($offset);
    }

    #[\ReturnTypeWillChange]
    public function offsetGet($offset)
    {
        return $this->getAttribute($offset);
    }
}
