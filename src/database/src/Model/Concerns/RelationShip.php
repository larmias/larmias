<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use InvalidArgumentException;
use Larmias\Database\Model;
use Larmias\Database\Model\Relations\BelongsTo;
use Larmias\Database\Model\Relations\BelongsToMany;
use Larmias\Database\Model\Relations\HasMany;
use Larmias\Database\Model\Relations\HasManyThrough;
use Larmias\Database\Model\Relations\HasOne;
use Larmias\Database\Model\Relations\HasOneThrough;
use Larmias\Database\Model\Relations\MorphMany;
use Larmias\Database\Model\Relations\MorphOne;
use Larmias\Database\Model\Relations\MorphTo;
use Larmias\Database\Model\Relations\MorphToMany;
use Larmias\Database\Model\Relations\Relation;
use Larmias\Stringable\Str;
use function array_key_exists;
use function Larmias\Support\class_basename;
use function str_contains;

/**
 * @mixin Model
 */
trait RelationShip
{
    /**
     * 关联方法名缓存
     * @var array
     */
    protected array $relationAttrCache = [];

    /**
     * 一对一关联
     * @param string $modelClass
     * @param string $foreignKey
     * @param string $localKey
     * @return HasOne
     */
    public function hasOne(string $modelClass, string $foreignKey = '', string $localKey = ''): HasOne
    {
        $foreignKey = $foreignKey ?: $this->getForeignKey($this->name);
        $localKey = $localKey ?: $this->getPrimaryKey();
        return new HasOne($this, $modelClass, $foreignKey, $localKey);
    }

    /**
     * 反向一对一关联
     * @param string $modelClass
     * @param string $foreignKey
     * @param string $localKey
     * @return BelongsTo
     */
    public function belongsTo(string $modelClass, string $foreignKey = '', string $localKey = ''): BelongsTo
    {
        $foreignKey = $foreignKey ?: $this->getForeignKey($modelClass);
        $localKey = $localKey ?: (new $modelClass)->getPrimaryKey();
        return new BelongsTo($this, $modelClass, $foreignKey, $localKey);
    }

    /**
     * 一对多关联
     * @param string $modelClass
     * @param string $foreignKey
     * @param string $localKey
     * @return HasMany
     */
    public function hasMany(string $modelClass, string $foreignKey = '', string $localKey = ''): HasMany
    {
        $foreignKey = $foreignKey ?: $this->getForeignKey($this->name);
        $localKey = $localKey ?: $this->getPrimaryKey();
        return new HasMany($this, $modelClass, $foreignKey, $localKey);
    }

    /**
     * 多对多关联
     * @param string $modelClass
     * @param string $middleClass
     * @param string $foreignKey
     * @param string $localKey
     * @return BelongsToMany
     */
    public function belongsToMany(string $modelClass, string $middleClass, string $foreignKey = '', string $localKey = ''): BelongsToMany
    {
        $foreignKey = $foreignKey ?: Str::snake(class_basename($modelClass)) . '_id';
        $localKey = $localKey ?: $this->getForeignKey($this->name);
        return new BelongsToMany($this, $modelClass, $middleClass, $foreignKey, $localKey);
    }

    /**
     * 多态反向关联（父模型持有类型 + 主键）
     * @param string $name
     * @return MorphTo
     */
    public function morphTo(string $name = ''): MorphTo
    {
        $name = $name ?: $this->guessRelationName();

        if ($name === '') {
            throw new InvalidArgumentException('morphTo 需要指定关联名');
        }

        return new MorphTo($this, $name . '_type', $name . '_id');
    }

    /**
     * 多态一对一
     * @param string $modelClass
     * @param string $name
     * @param string $typeField
     * @param string $idField
     * @param string $localKey
     * @return MorphOne
     */
    public function morphOne(
        string $modelClass,
        string $name,
        string $typeField = '',
        string $idField = '',
        string $localKey = ''
    ): MorphOne {
        return new MorphOne(
            $this,
            $modelClass,
            $typeField ?: $name . '_type',
            $this->getMorphClass(),
            $idField ?: $name . '_id',
            $localKey ?: $this->getPrimaryKey()
        );
    }

    /**
     * 多态一对多
     * @param string $modelClass
     * @param string $name
     * @param string $typeField
     * @param string $idField
     * @param string $localKey
     * @return MorphMany
     */
    public function morphMany(
        string $modelClass,
        string $name,
        string $typeField = '',
        string $idField = '',
        string $localKey = ''
    ): MorphMany {
        return new MorphMany(
            $this,
            $modelClass,
            $typeField ?: $name . '_type',
            $this->getMorphClass(),
            $idField ?: $name . '_id',
            $localKey ?: $this->getPrimaryKey()
        );
    }

    /**
     * 多态多对多
     * @param string $modelClass
     * @param string $name
     * @param string $middleClass
     * @param string $foreignPivotKey 中间表父模型侧字段
     * @param string $relatedPivotKey 中间表关联模型侧字段
     * @return MorphToMany
     */
    public function morphToMany(
        string $modelClass,
        string $name,
        string $middleClass,
        string $foreignPivotKey = '',
        string $relatedPivotKey = ''
    ): MorphToMany {
        return new MorphToMany(
            $this,
            $modelClass,
            $middleClass,
            $relatedPivotKey ?: Str::snake(class_basename($modelClass)) . '_id',
            $foreignPivotKey ?: $name . '_id',
            $name . '_type',
            $this->getMorphClass()
        );
    }

    /**
     * 多态多对多（反向：被哪些模型关联）
     * @param string $modelClass
     * @param string $name
     * @param string $middleClass
     * @param string $foreignPivotKey 中间表父模型侧字段
     * @param string $relatedPivotKey 中间表关联模型侧字段
     * @return MorphToMany
     */
    public function morphedByMany(
        string $modelClass,
        string $name,
        string $middleClass,
        string $foreignPivotKey = '',
        string $relatedPivotKey = ''
    ): MorphToMany {
        return new MorphToMany(
            $this,
            $modelClass,
            $middleClass,
            $relatedPivotKey ?: $name . '_id',
            $foreignPivotKey ?: $this->getForeignKey($this->name),
            $name . '_type',
            (new $modelClass())->getMorphClass()
        );
    }

    /**
     * 推断关联方法名（morphTo 未显式指定时）
     * @return string
     */
    protected function guessRelationName(): string
    {
        $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 4);

        return (string)($trace[2]['function'] ?? '');
    }

    /**
     * 远程一对一关联
     * @param string $modelClass
     * @param string $throughClass
     * @param string $firstKey
     * @param string $secondKey
     * @param string $localKey
     * @param string $secondLocalKey
     * @return HasOneThrough
     */
    public function hasOneThrough(
        string $modelClass,
        string $throughClass,
        string $firstKey = '',
        string $secondKey = '',
        string $localKey = '',
        string $secondLocalKey = ''
    ): HasOneThrough {
        return new HasOneThrough(
            $this,
            $modelClass,
            $throughClass,
            ...$this->throughKeys($throughClass, $firstKey, $secondKey, $localKey, $secondLocalKey)
        );
    }

    /**
     * 远程一对多关联
     * @param string $modelClass
     * @param string $throughClass
     * @param string $firstKey
     * @param string $secondKey
     * @param string $localKey
     * @param string $secondLocalKey
     * @return HasManyThrough
     */
    public function hasManyThrough(
        string $modelClass,
        string $throughClass,
        string $firstKey = '',
        string $secondKey = '',
        string $localKey = '',
        string $secondLocalKey = ''
    ): HasManyThrough {
        return new HasManyThrough(
            $this,
            $modelClass,
            $throughClass,
            ...$this->throughKeys($throughClass, $firstKey, $secondKey, $localKey, $secondLocalKey)
        );
    }

    /**
     * 解析远程关联键
     * @param string $throughClass
     * @param string $firstKey
     * @param string $secondKey
     * @param string $localKey
     * @param string $secondLocalKey
     * @return array
     */
    protected function throughKeys(
        string $throughClass,
        string $firstKey,
        string $secondKey,
        string $localKey,
        string $secondLocalKey
    ): array {
        return [
            $firstKey ?: $this->getForeignKey($this->name),
            $secondKey ?: $this->getForeignKey($throughClass),
            $localKey ?: $this->getPrimaryKey(),
            $secondLocalKey ?: (new $throughClass())->getPrimaryKey(),
        ];
    }

    /**
     * 设置关联
     * @param string $name
     * @param mixed $relation
     * @return Model|RelationShip
     */
    public function setRelation(string $name, mixed $relation): self
    {
        $this->relations[$name] = $relation;
        unset($this->get[$name]);

        return $this;
    }

    /**
     * 获取关联（未加载返回默认值）
     * @param string $name
     * @param mixed $default
     * @return mixed
     */
    public function getRelation(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->relations) ? $this->relations[$name] : $default;
    }

    /**
     * 关联是否已加载
     * @param string $name
     * @return bool
     */
    public function isRelationLoaded(string $name): bool
    {
        return array_key_exists($name, $this->relations);
    }

    /**
     * 移除已加载的关联
     * @param string $name
     * @return Model|RelationShip
     */
    public function unsetRelation(string $name): self
    {
        unset($this->relations[$name], $this->get[$name]);

        return $this;
    }

    /**
     * 获取全部已加载关联
     * @return array
     */
    public function getRelations(): array
    {
        return $this->relations;
    }

    /**
     * 获取关联数据
     * @param string $name
     * @return mixed
     */
    protected function getRelationData(string $name): mixed
    {
        $relation = $this->{$name}();
        return $relation instanceof Relation ? $relation->getRelation() : null;
    }

    /**
     * 获取关联属性
     * @param string $name
     * @return string|null
     */
    public function getRelationAttr(string $name): ?string
    {
        $name = Str::camel($name);

        if (array_key_exists($name, $this->relationAttrCache)) {
            return $this->relationAttrCache[$name];
        }

        $result = method_exists($this, $name) && !method_exists(Model::class, $name) ? $name : null;

        return $this->relationAttrCache[$name] = $result;
    }

    /**
     * 获取外键key
     * @param string $name
     * @return string
     */
    protected function getForeignKey(string $name): string
    {
        if (str_contains($name, '\\')) {
            $name = class_basename($name);
        }

        return Str::snake($name) . '_id';
    }
}