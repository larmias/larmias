<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Relations;

use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\CollectionInterface;

use function array_key_first;
use function is_array;

/**
 * 远程一对多关联（父模型 → 中间模型 → 关联模型）
 *
 * 例：Country hasManyThrough Post through User
 * SQL: posts join users on users.id = posts.user_id where users.country_id = ?
 */
class HasManyThrough extends Relation
{
    /**
     * 预载入时回填父键的字段别名
     * @var string
     */
    public const THROUGH_KEY = '__through_key';

    /**
     * 中间表别名序号
     * @var int
     */
    protected static int $throughSequence = 0;

    /**
     * 中间模型表名缓存
     * @var string|null
     */
    protected ?string $throughTable = null;

    /**
     * 中间表 SQL 别名
     * @var string
     */
    protected string $throughAlias;

    /**
     * @param Model $parent
     * @param string $modelClass
     * @param string $throughClass
     * @param string $firstKey 中间表指向父模型的外键
     * @param string $secondKey 关联表指向中间模型的外键
     * @param string $localKey 父模型本地键
     * @param string $secondLocalKey 中间模型本地键
     */
    public function __construct(
        Model $parent,
        string $modelClass,
        protected string $throughClass,
        protected string $firstKey,
        protected string $secondKey,
        string $localKey,
        protected string $secondLocalKey
    ) {
        parent::__construct($parent, $modelClass, $secondKey, $localKey);

        $this->throughAlias = 'through_' . (++self::$throughSequence);
    }

    /**
     * 父模型关联键值
     * @return mixed
     */
    public function getParentKeyValue(): mixed
    {
        return $this->parent->getDataValue($this->localKey);
    }

    /**
     * 构建关联查询（join 中间表）
     * @return void
     */
    protected function initQuery(): void
    {
        $relatedRef = $this->getRelatedReference();
        if ($this->relatedAlias !== null) {
            $this->applyRelatedAlias($this->query);
        }

        $this->query->join(
            [$this->getThroughTable() => $this->throughAlias],
            [$this->throughAlias . '.' . $this->secondLocalKey, $relatedRef . '.' . $this->secondKey]
        );

        if (empty($this->query->getOptions()['field'])) {
            $this->query->field($relatedRef . '.*');
        }
    }

    /**
     * 父键约束
     * @return void
     */
    protected function addConstraints(): void
    {
        $value = $this->getParentKeyValue();

        if ($value === null) {
            $this->query->setOptions(['empty_relation' => true], true);
            return;
        }

        $this->query->where($this->throughAlias . '.' . $this->firstKey, $value);
    }

    /**
     * 预载入约束
     * @param CollectionInterface $models
     * @return void
     */
    public function addEagerConstraints(CollectionInterface $models): void
    {
        $values = $this->collectKeyValues($models, $this->localKey);

        if (empty($values)) {
            $this->getQuery()->whereRaw('1 = 0');
            return;
        }

        $this->getQuery()->whereIn($this->throughAlias . '.' . $this->firstKey, $values);
        $this->getQuery()->fieldRaw(
            $this->throughAlias . '.' . $this->firstKey . ' as ' . self::THROUGH_KEY
        );
    }

    /**
     * 回填预载入结果
     * @param array $models
     * @param CollectionInterface $results
     * @param string $relation
     * @return void
     */
    public function match(array $models, CollectionInterface $results, string $relation): void
    {
        $dictionary = [];

        foreach ($results as $result) {
            $key = $result->getDataValue(self::THROUGH_KEY);
            unset($result->{self::THROUGH_KEY});
            $dictionary[$key][] = $result;
        }

        foreach ($models as $model) {
            $key = $model->getDataValue($this->localKey);
            $items = $dictionary[$key] ?? [];

            $model->setRelation($relation, $this->isOne() ? ($items[0] ?? null) : $this->newModelCollection($items));
        }
    }

    /**
     * 存在性查询列
     * @param string $outerTable
     * @return array
     */
    protected function getExistenceColumns(string $outerTable): array
    {
        return [$this->throughAlias . '.' . $this->firstKey, $outerTable . '.' . $this->localKey];
    }

    /**
     * 设置关联表别名（自关联场景）
     * @param string $alias
     * @return static
     */
    public function setRelatedAlias(string $alias): static
    {
        if ($this->relatedAlias === $alias) {
            return $this;
        }

        $this->relatedAlias = $alias;

        if ($this->initQuery) {
            $this->rebuildQuery();
        }

        return $this;
    }

    /**
     * 获取关联数据
     * @return mixed
     */
    public function getRelation(): mixed
    {
        if ($this->getParentKeyValue() === null) {
            return $this->newModelCollection();
        }

        return $this->query()->get();
    }

    /**
     * 中间模型表名
     * @return string
     */
    public function getThroughTable(): string
    {
        if ($this->throughTable === null) {
            $table = $this->newThroughModel()->newQuery()->getTable();

            if (is_array($table)) {
                $table = (string)array_key_first($table);
            }

            $this->throughTable = $table;
        }

        return $this->throughTable;
    }

    /**
     * 实例化中间模型
     * @param array $data
     * @return Model
     */
    public function newThroughModel(array $data = []): Model
    {
        return new $this->throughClass($data);
    }

    /**
     * 是否是一对一
     * @return bool
     */
    protected function isOne(): bool
    {
        return false;
    }

    /**
     * 使用新别名重建查询（保留已应用的查询条件）
     * @return void
     */
    protected function rebuildQuery(): void
    {
        $options = $this->query->getOptions();

        $this->query = $this->newModel()->newQuery();
        $this->initQuery();

        foreach (['where', 'having', 'group', 'order', 'limit', 'offset', 'union'] as $key) {
            if (!empty($options[$key])) {
                $this->query->setOptions([$key => $options[$key]], true);
            }
        }
    }
}
