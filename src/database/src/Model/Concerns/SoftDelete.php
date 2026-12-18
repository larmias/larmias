<?php

declare(strict_types=1);

namespace Larmias\Database\Model\Concerns;

use Closure;
use Larmias\Database\Model;
use Larmias\Database\Model\Contracts\QueryInterface;

use function date;
use function time;

/**
 * @mixin Model
 */
trait SoftDelete
{
    /**
     * 是否包含软删除数据.
     */
    protected bool $withTrashed = false;

    /**
     * 软删除字段.
     */
    protected string $softDeleteField = 'deleted';

    /**
     * 软删除默认值
     */
    protected int|string|null $softDeleteDefaultValue = 0;

    /**
     * 设置是否强制删除.
     */
    protected bool $forceDelete = false;

    /**
     * 判断当前实例是否被软删除.
     */
    public function trashed(): bool
    {
        $value = $this->getOriginValue($this->softDeleteField);
        if (is_null($this->softDeleteDefaultValue)) {
            return $value !== null;
        }
        return $value != $this->softDeleteDefaultValue;
    }

    /**
     * 查询包含软删除数据.
     */
    public static function withTrashed(): QueryInterface
    {
        return static::make()->withTrashedData(true)->newQuery();
    }

    /**
     * 查询包含软删除数据.
     */
    public function queryWithTrashed(): QueryInterface
    {
        return $this->withTrashedData(true)->newQuery();
    }

    /**
     * 只查询软删除数据.
     */
    public static function onlyTrashed(): QueryInterface
    {
        $model = new static();
        $query = $model->newQuery();
        $model->withInTrashed($query);
        return $query;
    }

    /**
     * 只查询软删除数据.
     */
    public function queryOnlyTrashed(): QueryInterface
    {
        $query = $this->newQuery();
        $this->withInTrashed($query);
        return $query;
    }

    /**
     * 删除.
     */
    public function delete(): bool
    {
        if (($this->trashed() && ! $this->isForceDelete()) || ! $this->isExists()) {
            return false;
        }

        return $this->whenFireEvent(['deleting', 'deleted'], function (Closure $before, Closure $after) {
            if (! $before()) {
                return false;
            }

            if ($this->isForceDelete()) {
                $result = $this->newQuery()->removeOptions('soft_delete')->delete() > 0;
            } else {
                $result = $this->save([
                    $this->softDeleteField => $this->getSoftDeleteValue(),
                ]);
            }

            if ($result) {
                // 软删除只改变软删除标记，记录本身仍存在；物理删除才清除持久化状态
                if ($this->isForceDelete()) {
                    $this->setExists(false);
                }
                $after();
            }

            return $result;
        });
    }

    /**
     * 恢复被软删除的记录.
     */
    public function restore(): bool
    {
        if (! $this->trashed() || ! $this->isExists()) {
            return false;
        }

        return $this->whenFireEvent(['restoring', 'restored'], function (Closure $before, Closure $after) {
            if (! $before()) {
                return false;
            }
            $data = [$this->softDeleteField => $this->softDeleteDefaultValue];
            $result = $this->save($data);

            if ($result) {
                $this->setExists(true);
                $after();
            }

            return $result;
        });
    }

    /**
     * 是否强制删除.
     */
    public function isForceDelete(): bool
    {
        return $this->forceDelete;
    }

    /**
     * 设置强制删除.
     * @return Model|SoftDelete
     */
    public function forceDelete(bool $forceDelete = true): self
    {
        $this->forceDelete = $forceDelete;
        return $this;
    }

    /**
     * 获取软删除字段值
     */
    protected function getSoftDeleteValue(): int|string|null
    {
        return match ($this->getSoftDeleteFieldType()) {
            'datetime' => date('Y-m-d H:i:s.u', time()),
            'timestamp' => time(),
            'integer', 'int' => 1,
            default => null,
        };
    }

    /**
     * 获取软删除字段类型.
     */
    protected function getSoftDeleteFieldType(): string
    {
        $timeType = $this->getTimeType($this->softDeleteField);

        if ($timeType !== null) {
            return $this->splitCastType($timeType)[0];
        }

        return $this->cast[$this->softDeleteField] ?? 'integer';
    }

    /**
     * 查询排除软删除字段.
     */
    protected function withNoTrashed(QueryInterface $query): void
    {
        $softDeleteField = '{table}.' . $this->softDeleteField;
        $condition = $this->softDeleteDefaultValue === null ? ['null'] : ['=', $this->softDeleteDefaultValue];
        $query->useSoftDelete($softDeleteField, $condition, fn () => $this->getSoftDeleteValue(), $this->softDeleteField);
    }

    /**
     * 查询软删除字段.
     */
    protected function withInTrashed(QueryInterface $query): void
    {
        $softDeleteField = '{table}.' . $this->softDeleteField;
        $condition = $this->softDeleteDefaultValue === null ? ['not null'] : ['<>', $this->softDeleteDefaultValue];
        $query->useSoftDelete($softDeleteField, $condition, fn () => $this->getSoftDeleteValue(), $this->softDeleteField);
    }

    /**
     * 是否包含软删除数据.
     * @return Model|SoftDelete
     */
    protected function withTrashedData(bool $withTrashed): self
    {
        $this->withTrashed = $withTrashed;
        return $this;
    }
}
